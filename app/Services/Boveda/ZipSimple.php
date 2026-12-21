<?php

namespace App\Services\Boveda;

use RuntimeException;

/**
 * Escritor .zip mínimo para cuando PHP no trae la extensión zip (el PHP local de Laragon no la tiene).
 * Ver docs/boveda/01-diseno.md §9.3.
 *
 * - Escribe en streaming al archivo: cada entrada se comprime por bloques (deflate crudo, el mismo
 *   formato que gzdeflate) y solo el directorio central queda en memoria.
 * - Nombres en UTF-8 (bit 11 de las banderas), así "Categorías" se ve bien en Windows y macOS.
 * - Sin ZIP64: máximo 65,535 entradas y 4 GB (de sobra para las bóvedas).
 */
class ZipSimple
{
    private const BLOQUE = 1048576; // 1 MB
    private const BANDERA_UTF8 = 0x0800;
    private const METODO_DEFLATE = 8;
    private const VERSION = 20; // 2.0: deflate
    private const LIMITE_32 = 0xFFFFFFFF;

    /** @var resource */
    private $fp;

    /** @var string[] registros del directorio central ya empaquetados */
    private array $central = [];

    private bool $cerrado = false;

    public function __construct(string $ruta)
    {
        $fp = @fopen($ruta, 'w+b');
        if ($fp === false) {
            throw new RuntimeException("No se pudo crear el zip: {$ruta}");
        }
        $this->fp = $fp;
    }

    /** Agrega un archivo del disco leyéndolo por bloques. */
    public function agregarArchivo(string $rutaArchivo, string $nombreEnZip, ?int $modificado = null): void
    {
        $in = @fopen($rutaArchivo, 'rb');
        if ($in === false) {
            throw new RuntimeException("No se pudo leer: {$rutaArchivo}");
        }

        try {
            $this->agregarFlujo(function () use ($in): ?string {
                if (feof($in)) {
                    return null;
                }
                $bloque = fread($in, self::BLOQUE);

                return $bloque === false ? null : $bloque;
            }, $nombreEnZip, $modificado ?? (int) @filemtime($rutaArchivo));
        } finally {
            fclose($in);
        }
    }

    /** Agrega una entrada a partir de un string. */
    public function agregarTexto(string $nombreEnZip, string $contenido, ?int $modificado = null): void
    {
        $entregado = false;
        $this->agregarFlujo(function () use (&$entregado, $contenido): ?string {
            if ($entregado) {
                return null;
            }
            $entregado = true;

            return $contenido;
        }, $nombreEnZip, $modificado ?? time());
    }

    /**
     * @param callable(): ?string $siguiente devuelve el siguiente bloque o null al terminar
     */
    private function agregarFlujo(callable $siguiente, string $nombre, int $modificado): void
    {
        if ($this->cerrado) {
            throw new RuntimeException('El zip ya se cerró.');
        }
        if (count($this->central) >= 0xFFFF) {
            throw new RuntimeException('Demasiadas entradas para un zip sin ZIP64.');
        }

        $nombre = ltrim(str_replace('\\', '/', $nombre), '/');
        [$hora, $fecha] = self::fechaDos($modificado);
        $offset = ftell($this->fp);

        // Encabezado local con CRC y tamaños en cero; se corrigen al terminar (el archivo admite fseek).
        $this->escribir($this->encabezadoLocal($nombre, $hora, $fecha, 0, 0, 0));
        $inicioDatos = ftell($this->fp);

        $crc = hash_init('crc32b');
        $tamano = 0;
        $comprimido = 0;

        if (function_exists('deflate_init')) {
            $contexto = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
            while (($bloque = $siguiente()) !== null) {
                hash_update($crc, $bloque);
                $tamano += strlen($bloque);
                $salida = deflate_add($contexto, $bloque, ZLIB_NO_FLUSH);
                $comprimido += strlen($salida);
                $this->escribir($salida);
            }
            $salida = deflate_add($contexto, '', ZLIB_FINISH);
            $comprimido += strlen($salida);
            $this->escribir($salida);
        } else {
            // Sin deflate incremental: se junta la entrada y se comprime de una vez con gzdeflate.
            $todo = '';
            while (($bloque = $siguiente()) !== null) {
                $todo .= $bloque;
            }
            hash_update($crc, $todo);
            $tamano = strlen($todo);
            $salida = gzdeflate($todo, 6);
            if ($salida === false) {
                throw new RuntimeException("No se pudo comprimir: {$nombre}");
            }
            $comprimido = strlen($salida);
            $this->escribir($salida);
        }

        $fin = ftell($this->fp);
        if ($tamano > self::LIMITE_32 || $fin > self::LIMITE_32) {
            throw new RuntimeException('El zip pasa de 4 GB (no se soporta ZIP64).');
        }

        $crcInt = (int) hexdec(hash_final($crc));

        fseek($this->fp, $offset);
        $this->escribir($this->encabezadoLocal($nombre, $hora, $fecha, $crcInt, $comprimido, $tamano));
        fseek($this->fp, $fin);

        if ($fin - $inicioDatos !== $comprimido) {
            throw new RuntimeException("Tamaño comprimido inconsistente en {$nombre}.");
        }

        $this->central[] = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            self::VERSION | (3 << 8), // hecho en "UNIX" (permite atributos externos), versión 2.0
            self::VERSION,
            self::BANDERA_UTF8,
            self::METODO_DEFLATE,
            $hora,
            $fecha,
            $crcInt,
            $comprimido,
            $tamano,
            strlen($nombre),
            0, // extra
            0, // comentario
            0, // disco
            0, // atributos internos
            (0100644 << 16), // atributos externos: archivo normal rw-r--r--
            $offset
        ) . $nombre;
    }

    private function encabezadoLocal(string $nombre, int $hora, int $fecha, int $crc, int $comprimido, int $tamano): string
    {
        return pack(
            'VvvvvvVVVvv',
            0x04034b50,
            self::VERSION,
            self::BANDERA_UTF8,
            self::METODO_DEFLATE,
            $hora,
            $fecha,
            $crc,
            $comprimido,
            $tamano,
            strlen($nombre),
            0
        ) . $nombre;
    }

    /** Escribe el directorio central y cierra el archivo. Devuelve el número de entradas. */
    public function cerrar(): int
    {
        if ($this->cerrado) {
            return count($this->central);
        }

        $inicio = ftell($this->fp);
        foreach ($this->central as $registro) {
            $this->escribir($registro);
        }
        $largo = ftell($this->fp) - $inicio;
        $n = count($this->central);

        $this->escribir(pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, $largo, $inicio, 0));
        fclose($this->fp);
        $this->cerrado = true;
        $this->central = [];

        return $n;
    }

    public function __destruct()
    {
        if (!$this->cerrado && is_resource($this->fp)) {
            fclose($this->fp);
        }
    }

    private function escribir(string $datos): void
    {
        if ($datos === '') {
            return;
        }
        if (fwrite($this->fp, $datos) !== strlen($datos)) {
            throw new RuntimeException('No se pudo escribir el zip (¿disco lleno?).');
        }
    }

    /** @return array{0: int, 1: int} [hora, fecha] en formato MS-DOS */
    private static function fechaDos(int $timestamp): array
    {
        $t = getdate($timestamp > 0 ? $timestamp : time());
        if ($t['year'] < 1980) {
            return [0, (1 << 5) | 1];
        }

        $hora = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $fecha = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];

        return [$hora, $fecha];
    }
}
