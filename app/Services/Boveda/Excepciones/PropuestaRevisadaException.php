<?php

namespace App\Services\Boveda\Excepciones;

/** La propuesta ya fue aprobada o rechazada (409). */
class PropuestaRevisadaException extends BovedaException
{
    public function __construct(string $estado)
    {
        parent::__construct("Esta propuesta ya fue {$estado}.");
    }

    public function status(): int
    {
        return 409;
    }
}
