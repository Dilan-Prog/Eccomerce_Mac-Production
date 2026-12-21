<?php

namespace App\Services\Boveda\Excepciones;

use RuntimeException;

/**
 * Error de negocio de la Bóveda (panel). El controlador lo convierte en
 * `{"status":"error","message":…}` con el código de status() (422 por defecto).
 * `campo` (opcional) indica qué campo del formulario lo causó, para `errors`.
 */
class BovedaException extends RuntimeException
{
    public function __construct(string $message, private ?string $campo = null)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return 422;
    }

    public function campo(): ?string
    {
        return $this->campo;
    }
}
