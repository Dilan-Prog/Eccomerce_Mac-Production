<?php

namespace Tests\Support;

/**
 * Lector .zip mínimo en PHP puro para las pruebas (el PHP local no trae la extensión zip).
 * Recorre el directorio central, valida firmas, banderas y CRC32, y descomprime cada entrada.
 */
trait LeeZip
{
    /**
     * @return array<string, array{contenido: string, utf8: bool, metodo: int}> nombre => datos
     */
    protected function leerZip(string $binario): array
    {
        $eocd = strrpos($binario, "PK\x05\x06");
        $this->assertNotFalse($eocd, 'Falta el fin del directorio central.');

        $fin = unpack('Vfirma/vdisco/vdiscoCd/ventradasDisco/ventradas/Vlargo/Voffset/vcomentario', substr($binario, $eocd, 22));
        $this->assertSame($fin['entradasDisco'], $fin['entradas']);
        $this->assertSame($eocd, $fin['offset'] + $fin['largo'], 'El directorio central no termina donde empieza el EOCD.');

        $entradas = [];
        $pos = $fin['offset'];
        for ($i = 0; $i < $fin['entradas']; $i++) {
            $c = unpack(
                'Vfirma/vhecho/vnecesita/vbanderas/vmetodo/vhora/vfecha/Vcrc/Vcomprimido/Vtamano/vnombre/vextra/vcomentario/vdisco/vinternos/Vexternos/Voffset',
                substr($binario, $pos, 46)
            );
            $this->assertSame(0x02014b50, $c['firma'], "Firma central inválida en la entrada {$i}.");
            $nombre = substr($binario, $pos + 46, $c['nombre']);
            $pos += 46 + $c['nombre'] + $c['extra'] + $c['comentario'];

            $l = unpack('Vfirma/vnecesita/vbanderas/vmetodo/vhora/vfecha/Vcrc/Vcomprimido/Vtamano/vnombre/vextra', substr($binario, $c['offset'], 30));
            $this->assertSame(0x04034b50, $l['firma'], "Firma local inválida en {$nombre}.");
            $this->assertSame($nombre, substr($binario, $c['offset'] + 30, $l['nombre']));
            if (($l['banderas'] & 0x08) === 0) {
                $this->assertSame($c['crc'], $l['crc'], "CRC del encabezado local distinto en {$nombre}.");
                $this->assertSame($c['comprimido'], $l['comprimido']);
            }

            $datos = substr($binario, $c['offset'] + 30 + $l['nombre'] + $l['extra'], $c['comprimido']);
            $contenido = match ($c['metodo']) {
                0 => $datos,
                8 => gzinflate($datos),
                default => $this->fail("Método de compresión no soportado ({$c['metodo']}) en {$nombre}."),
            };
            $this->assertNotFalse($contenido, "No se pudo descomprimir {$nombre}.");
            $this->assertSame($c['tamano'], strlen($contenido), "Tamaño distinto en {$nombre}.");
            $this->assertSame($c['crc'], (int) hexdec(hash('crc32b', $contenido)), "CRC32 distinto en {$nombre}.");

            $entradas[$nombre] = [
                'contenido' => $contenido,
                'utf8' => ($c['banderas'] & 0x0800) !== 0,
                'metodo' => $c['metodo'],
            ];
        }

        return $entradas;
    }
}
