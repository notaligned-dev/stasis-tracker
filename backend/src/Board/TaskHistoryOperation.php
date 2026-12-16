<?php

namespace App\Board;

enum TaskHistoryOperation: string
{
    case Created = 'created';
    case Updated = 'updated';
    case CompletionChanged = 'completion_changed';
    case Moved = 'moved';
    case PlacementAdded = 'placement_added';
    case PlacementRemoved = 'placement_removed';
    case Archived = 'archived';
    case Restored = 'restored';
    case SubtaskCreated = 'subtask_created';
    case SubtaskLinked = 'subtask_linked';
    case SubtaskUnlinked = 'subtask_unlinked';
    case RelationAdded = 'relation_added';
    case RelationRemoved = 'relation_removed';
}
