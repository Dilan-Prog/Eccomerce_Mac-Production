<?php

namespace App\Services\Boveda\Excepciones;

/** Ruta vacía, con caracteres no válidos, en una carpeta excluida o ya ocupada en la bóveda. */
class RutaInvalidaException extends BovedaException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 'ruta');
    }
}
