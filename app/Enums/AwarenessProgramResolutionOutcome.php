<?php

namespace App\Enums;

enum AwarenessProgramResolutionOutcome: string
{
    case Created = 'created';
    case Reused = 'reused';
    case Blocked = 'blocked';
}
