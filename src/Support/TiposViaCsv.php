<?php

namespace InformaticadosLago\CensoVias\Support;

use RuntimeException;

/**
 * Parsea el fichero TiposVia.csv (TIPO_VIA;SINONIMO;DESCRIPCION;...) y construye
 * un mapa código-de-tipo => descripción.
 *
 * Un mismo código puede aparecer en varias filas (sinónimos regionales). Se
 * toma como descripción canónica la de la fila donde SINONIMO == TIPO_VIA; si
 * no la hay, la primera que aparezca.
 */
class TiposViaCsv
{
    /**
     * @return array<string, string> código (sin espacios) => descripción
     */
    public static function load(
        string $path,
        string $delimiter = ';',
        int $codeColumn = 0,
        int $synonymColumn = 1,
        int $descriptionColumn = 2,
    ): array {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el fichero de tipos: {$path}");
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException("No se pudo abrir el fichero de tipos: {$path}");
        }

        $map      = [];
        $canonical = []; // códigos ya fijados por su fila canónica
        $first     = true;

        try {
            while (($cols = fgetcsv($fh, 0, $delimiter, '"', '\\')) !== false) {
                if ($first) {
                    $first = false; // cabecera (puede llevar BOM); se descarta
                    continue;
                }

                $code = self::clean($cols[$codeColumn] ?? '');
                if ($code === '') {
                    continue;
                }

                $synonym     = self::clean($cols[$synonymColumn] ?? '');
                $description  = self::clean($cols[$descriptionColumn] ?? '');
                $isCanonical  = $synonym !== '' && $synonym === $code;

                if (! isset($map[$code]) || ($isCanonical && ! isset($canonical[$code]))) {
                    $map[$code] = $description;
                    if ($isCanonical) {
                        $canonical[$code] = true;
                    }
                }
            }
        } finally {
            fclose($fh);
        }

        return $map;
    }

    private static function clean(string $value): string
    {
        // Quita BOM UTF-8 si viene pegado y espacios sobrantes.
        return trim(str_replace("\xEF\xBB\xBF", '', $value));
    }
}
