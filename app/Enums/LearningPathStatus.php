<?php

namespace App\Enums;

enum LearningPathStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Inactive = 'inactive';
}
