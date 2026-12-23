<?php

namespace App\Messaging;

enum ExecutionResult
{
    /** O efeito rodou agora. */
    case Ran;

    /** Ja tinha sido concluido antes: pode confirmar a mensagem. */
    case Duplicate;

    /** Alguem reservou e nao concluiu (esta rodando, ou morreu no meio): tente mais tarde. */
    case InProgress;
}
