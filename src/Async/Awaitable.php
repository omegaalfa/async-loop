<?php

declare(strict_types=1);

namespace Async;

/**
 * Interface para objetos que podem ser aguardados.
 * 
 * Pode produzir valores diferentes em múltiplas chamadas await.
 * Não impõe limitações no número de mudanças de estado.
 */
interface Awaitable
{
}
