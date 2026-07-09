<?php

namespace InformaticadosLago\CensoVias\Support;

use RuntimeException;

/**
 * Lee un fichero de ancho fijo (como el VIAS del Censo Electoral) y devuelve
 * cada registro como un array asociativo campo => valor.
 *
 * El corte se hace sobre los BYTES originales (en el fichero cada carácter
 * ocupa 1 byte, por eso las posiciones del diseño de registro son válidas), y
 * solo después se convierte cada campo a UTF-8. Convertir la línea entera antes
 * de cortar desplazaría las posiciones por culpa de los caracteres multibyte.
 */
class FixedWidthReader
{
    /**
     * @param array<string, array{0:int,1:int}> $fields  campo => [inicio, fin] (1-based, inclusivo)
     */
    public function __construct(
        private array $fields,
        private string $encoding = 'ISO-8859-1',
        private int $recordLength = 0,
    ) {
    }

    /**
     * @return \Generator<int, array<string, string>>
     */
    public function read(string $path): \Generator
    {
        if (! is_readable($path)) {
            throw new RuntimeException("No se puede leer el fichero: {$path}");
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException("No se pudo abrir el fichero: {$path}");
        }

        try {
            $n = 0;
            while (($line = fgets($fh)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }

                $row = [];
                foreach ($this->fields as $name => [$start, $end]) {
                    $raw = substr($line, $start - 1, $end - $start + 1);
                    $row[$name] = trim(mb_convert_encoding($raw, 'UTF-8', $this->encoding));
                }

                yield $n++ => $row;
            }
        } finally {
            fclose($fh);
        }
    }
}
