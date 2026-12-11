<?php

namespace App\Enums;

enum RequestType: string
{
    case Adjustment = 'adjustment';
    case Feature = 'feature';
    case NewProject = 'new_project';
}
