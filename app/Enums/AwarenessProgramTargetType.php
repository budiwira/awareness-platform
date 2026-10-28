<?php

namespace App\Enums;

enum AwarenessProgramTargetType: string
{
    case AllLearners = 'all_learners';
    case OrganizationalUnits = 'organizational_units';
}
