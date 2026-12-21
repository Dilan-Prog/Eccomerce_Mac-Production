<?php

namespace App\Services\Boveda\Excepciones;

/**
 * El editor mandó un `version_base` distinto de la versión actual: alguien más guardó la nota
 * mientras se editaba (409). Ver docs/boveda/01-diseno.md §9.3.
 */
class ConflictoVersionException extends BovedaException
{
    public function __construct(public readonly int $versionActual, public readonly ?int $versionBase = null)
    {
        parent::__construct(
            "Alguien más cambió esta nota mientras la editabas (ahora va en la versión {$versionActual}). "
            . 'Recarga para ver sus cambios o guarda encima de ellos.'
        );
    }

    public function status(): int
    {
        return 409;
    }
}
