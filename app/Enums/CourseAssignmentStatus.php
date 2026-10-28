<?php

namespace App\Enums;

enum CourseAssignmentStatus: string
{
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case NeedsAttention = 'needs_attention';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** @return list<string> */
    public static function openValues(): array
    {
        return [
            self::Assigned->value,
            self::InProgress->value,
            self::NeedsAttention->value,
        ];
    }
}
