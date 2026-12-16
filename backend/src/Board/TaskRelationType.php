<?php

declare(strict_types=1);

namespace App\Board;

enum TaskRelationType: string
{
    case Blocks = 'blocks';
    case WaitsFor = 'waits_for';
    case Related = 'related';

    public function reverse(): self
    {
        return match ($this) {
            self::Blocks => self::WaitsFor,
            self::WaitsFor => self::Blocks,
            self::Related => self::Related,
        };
    }
}
