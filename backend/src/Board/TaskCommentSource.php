<?php

declare(strict_types=1);

namespace App\Board;

enum TaskCommentSource: string
{
    case Web = 'web';
    case Api = 'api';
    case Ai = 'ai';
}
