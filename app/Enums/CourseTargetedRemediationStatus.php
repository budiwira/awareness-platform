<?php

namespace App\Enums;

enum CourseTargetedRemediationStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
