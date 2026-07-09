<?php

namespace InformaticadosLago\CensoVias\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InformaticadosLago\CensoVias\Support\FixedWidthReader;
use InformaticadosLago\CensoVias\Support\TiposViaCsv;

class ImportCensoViasCommand extends Command
{
    protected $signature = 'informaticadoslago:censo-vias
        {vias : Ruta al fichero VIAS del Censo Electoral (ancho fijo)}
        {--tipos= : Ruta a TiposVia.csv (para rellenar la descripción de los tipos)}
        {--chunk=2000 : Nº de vías por lote de inserción}
        {--update-names : Actualizar también el nombre de los tipos de vía ya existentes}
        {--dry : No escribe nada; solo informa de lo que haría}';

    protected $description = 'Importa el callejero del Censo Electoral (fichero VIAS + TiposVia.csv) a las tablas de vías y tipos de vía, mediante upsert por clave natural (sin duplicar ni cambiar ids existentes).';

    private ConnectionInterface $db;

    /** @var array<string,int> código de tipo (sin espacios) => id */
    private array $tipoId = [];

    /** Nº total de registros del fichero (contado en la pasada de tipos). */
    private int $totalRecords = 0;

    public function handle(): int
    {
        @ini_set('memory_limit', '-1');

        $viasPath  = (string) $this->argument('vias');
        $tiposPath = $this->option('tipos') ? (string) $this->option('tipos') : null;
        $dry       = (bool) $this->option('dry');

        if (! is_readable($viasPath)) {
            $this->error("No se puede leer el fichero de vías: {$viasPath}");
            return self::FAILURE;
        }

        $this->db = DB::connection(config('censo-vias.connection'));

        if ($dry) {
            $this->warn('== DRY RUN: no se escribe nada en la base de datos ==');
        }

        // 1) Tipos de vía
        $this->importTipos($viasPath, $tiposPath, $dry);

        // 2) Vías
        return $this->importVias($viasPath, $dry);
    }

    /**
     * Garantiza que exista un tipo de vía por cada TVIA presente en el fichero,
     * conservando los ids de los que ya existen.
     */
    private function importTipos(string $viasPath, ?string $tiposPath, bool $dry): void
    {
        $cfg       = config('censo-vias.tipos');
        $csvCfg    = config('censo-vias.tipos_csv');
        $codigoCol = $cfg['columns']['codigo'];
        $nombreCol = $cfg['columns']['nombre'];

        // Descripciones desde TiposVia.csv (opcional).
        $descripciones = [];
        if ($tiposPath !== null) {
            $descripciones = TiposViaCsv::load(
                $tiposPath,
                $csvCfg['delimiter'],
                $csvCfg['code_column'],
                $csvCfg['synonym_column'],
                $csvCfg['description_column'],
            );
            $this->line('Tipos leídos de CSV: <info>' . count($descripciones) . '</info>');
        }

        // Tipos ya existentes: código (sin espacios) => [id, nombre]
        $existentes = [];
        $this->db->table($cfg['table'])
            ->select([$cfg['columns']['codigo'] . ' as codigo', $nombreCol . ' as nombre', 'id'])
            ->orderBy('id')
            ->each(function ($r) use (&$existentes) {
                $existentes[trim((string) $r->codigo)] = ['id' => (int) $r->id, 'nombre' => (string) $r->nombre];
            });

        // Códigos de tipo presentes en el fichero (con su forma tal cual, ya trim por el lector).
        $reader = new FixedWidthReader(
            config('censo-vias.vias_file.fields'),
            config('censo-vias.encoding'),
            (int) config('censo-vias.vias_file.record_length'),
        );

        $enFichero = [];
        $this->totalRecords = 0;
        foreach ($reader->read($viasPath) as $row) {
            $this->totalRecords++;
            $t = $row['tvia'];
            if ($t !== '') {
                $enFichero[$t] = true;
            }
        }

        $creados = 0;
        $actualizados = 0;
        $now = now();

        foreach (array_keys($enFichero) as $code) {
            if (isset($existentes[$code])) {
                $this->tipoId[$code] = $existentes[$code]['id'];

                // Actualización opcional del nombre si el CSV lo aporta y difiere.
                if ($this->option('update-names')
                    && isset($descripciones[$code])
                    && $descripciones[$code] !== ''
                    && $descripciones[$code] !== $existentes[$code]['nombre']) {
                    if (! $dry) {
                        $this->db->table($cfg['table'])
                            ->where('id', $existentes[$code]['id'])
                            ->update([$nombreCol => $descripciones[$code], 'updated_at' => $now]);
                    }
                    $actualizados++;
                }
                continue;
            }

            // Tipo nuevo.
            $data = [
                $codigoCol => $code,
                $nombreCol => $descripciones[$code] ?? $code,
            ];
            $data += (array) ($cfg['extra_defaults'] ?? []);
            if ($cfg['timestamps'] ?? false) {
                $data['created_at'] = $now;
                $data['updated_at'] = $now;
            }

            if ($dry) {
                $this->tipoId[$code] = -1; // marcador para el conteo de vías en dry-run
            } else {
                $this->tipoId[$code] = (int) $this->db->table($cfg['table'])->insertGetId($data);
            }
            $creados++;
        }

        $this->line(sprintf(
            'Tipos de vía → nuevos: <info>%d</info>, nombres actualizados: <info>%d</info>, existentes reutilizados: <info>%d</info>.',
            $creados,
            $actualizados,
            count($enFichero) - $creados,
        ));
    }

    private function importVias(string $viasPath, bool $dry): int
    {
        $cfg       = config('censo-vias.vias');
        $table     = $cfg['table'];
        $cols      = $cfg['columns'];
        $chunkSize = max(1, (int) $this->option('chunk'));
        $now       = now();

        // Mapa de municipios: "CPRO|CMUN" => id.
        $municipios = $this->buildMunicipiosMap();
        $this->line('Municipios cargados: <info>' . count($municipios) . '</info>');

        // Vías existentes por clave natural: "municipio|codigo" => [id, firma].
        [$existId, $existSig] = $this->loadExistingVias($cfg);
        $this->line('Vías existentes en BD: <info>' . count($existId) . '</info>');

        $reader = new FixedWidthReader(
            config('censo-vias.vias_file.fields'),
            config('censo-vias.encoding'),
            (int) config('censo-vias.vias_file.record_length'),
        );

        $insertBuffer = [];
        $newKeys = [];   // claves ya encoladas para inserción (evita duplicados del propio fichero)
        $inserted = $updated = $unchanged = $noMuni = 0;
        $noMuniSamples = [];

        $flush = function () use (&$insertBuffer, $table, $dry) {
            if ($insertBuffer === []) {
                return;
            }
            if (! $dry) {
                $this->db->table($table)->insert($insertBuffer);
            }
            $insertBuffer = [];
        };

        $bar = $this->output->createProgressBar($this->totalRecords);
        $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%%  %elapsed:6s%/%estimated:-6s%');
        $bar->setRedrawFrequency(max(1, intdiv($this->totalRecords ?: 1, 200)));
        $bar->start();

        foreach ($reader->read($viasPath) as $row) {
            $bar->advance();
            $muniKey = $row['cpro'] . '|' . $row['cmun'];
            $muniId  = $municipios[$muniKey] ?? null;

            if ($muniId === null) {
                $noMuni++;
                if (count($noMuniSamples) < 10) {
                    $noMuniSamples[$muniKey] = true;
                }
                continue;
            }

            $tipoId      = $this->tipoId[$row['tvia']] ?? null;
            $tipoId      = ($tipoId === -1) ? null : $tipoId; // dry-run: tipo aún no insertado
            $nombre      = $row['nvia'];
            $nombreCorto = $row['nviac'];
            $key         = $muniId . '|' . $row['cvia'];
            $sig         = crc32(($tipoId ?? '') . "\x1f" . $nombre . "\x1f" . $nombreCorto);

            if (isset($existId[$key])) {
                // Ya existe: actualizar en su misma fila solo si algo cambió.
                if (($existSig[$key] ?? null) === $sig) {
                    $unchanged++;
                    continue;
                }
                if (! $dry) {
                    $this->db->table($table)->where('id', $existId[$key])->update([
                        $cols['tipo']        => $tipoId,
                        $cols['nombre']      => $nombre,
                        $cols['nombrecorto'] => $nombreCorto,
                        'updated_at'         => $now,
                    ]);
                }
                $updated++;
                continue;
            }

            if (isset($newKeys[$key])) {
                continue; // el fichero repite esta vía; ya está encolada.
            }

            // Nueva vía.
            $data = [
                $cols['municipio']   => $muniId,
                $cols['codigo']      => $row['cvia'],
                $cols['tipo']        => $tipoId,
                $cols['nombre']      => $nombre,
                $cols['nombrecorto'] => $nombreCorto,
            ];
            $data += (array) ($cfg['extra_defaults'] ?? []);
            if ($cfg['timestamps'] ?? false) {
                $data['created_at'] = $now;
                $data['updated_at'] = $now;
            }

            $insertBuffer[] = $data;
            $newKeys[$key]  = true;
            $inserted++;

            if (count($insertBuffer) >= $chunkSize) {
                $flush();
            }
        }

        $flush();

        $bar->finish();
        $this->newLine(2);
        $this->info('== Resumen de vías ==');
        $this->table(
            ['Insertadas', 'Actualizadas', 'Sin cambios', 'Sin municipio'],
            [[$inserted, $updated, $unchanged, $noMuni]],
        );

        if ($noMuni > 0) {
            $this->warn('Vías sin municipio resoluble (CPRO|CMUN no encontrado). Ejemplos: '
                . implode(', ', array_keys($noMuniSamples)));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string,int> "CPRO|CMUN" => municipio_id
     */
    private function buildMunicipiosMap(): array
    {
        $m = config('censo-vias.municipio');

        $rows = $this->db->table($m['municipios_table'] . ' as mun')
            ->join(
                $m['provincias_table'] . ' as prov',
                'mun.' . $m['municipios_provincia_fk'],
                '=',
                'prov.' . $m['provincias_id'],
            )
            ->select([
                'mun.' . $m['municipios_id'] . ' as id',
                'prov.' . $m['provincias_codigo'] . ' as cpro',
                'mun.' . $m['municipios_codigo'] . ' as cmun',
            ])
            ->orderBy('mun.' . $m['municipios_id']);

        $map = [];
        $rows->each(function ($r) use (&$map) {
            $map[trim((string) $r->cpro) . '|' . trim((string) $r->cmun)] = (int) $r->id;
        });

        return $map;
    }

    /**
     * Carga las vías existentes indexadas por clave natural.
     *
     * @return array{0: array<string,int>, 1: array<string,int>} [id por clave, firma por clave]
     */
    private function loadExistingVias(array $cfg): array
    {
        $cols = $cfg['columns'];
        $id = [];
        $sig = [];

        $this->db->table($cfg['table'])
            ->select([
                'id',
                $cols['municipio'] . ' as muni',
                $cols['codigo'] . ' as codigo',
                $cols['tipo'] . ' as tipo',
                $cols['nombre'] . ' as nombre',
                $cols['nombrecorto'] . ' as nombrecorto',
            ])
            ->orderBy('id')
            ->chunk(50000, function ($chunk) use (&$id, &$sig) {
                foreach ($chunk as $r) {
                    $key = ((int) $r->muni) . '|' . $r->codigo;
                    $id[$key]  = (int) $r->id;
                    $sig[$key] = crc32(($r->tipo === null ? '' : (int) $r->tipo)
                        . "\x1f" . (string) $r->nombre
                        . "\x1f" . (string) $r->nombrecorto);
                }
            });

        return [$id, $sig];
    }
}
