<?php

declare(strict_types=1);



/**
 * Exceção lançada quando uma operação é cancelada
 * 
 * Definida no namespace raiz, pois é um mecanismo fundamental do PHP.
 * Estende Throwable diretamente para evitar supressão acidental por catch(\Exception)
 * e para separar claramente de erros regulares.
 */
class Cancellation extends \Error
{
    public function __construct(
        string $message = "",
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}
