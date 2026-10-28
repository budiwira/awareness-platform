<?php

namespace App\Enums;

enum AwarenessProgramCompletionPolicy: string
{
    case AcceptExistingCompletion = 'accept_existing_completion';
    case RequireFreshCompletion = 'require_fresh_completion';
}
