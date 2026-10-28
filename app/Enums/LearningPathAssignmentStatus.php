<?php

namespace App\Enums;

enum LearningPathAssignmentStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
