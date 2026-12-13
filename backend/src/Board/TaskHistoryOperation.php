<?php

namespace App\Board;

enum TaskHistoryOperation: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Moved = 'moved';
    case PlacementAdded = 'placement_added';
    case PlacementRemoved = 'placement_removed';
    case Archived = 'archived';
    case Restored = 'restored';
}
