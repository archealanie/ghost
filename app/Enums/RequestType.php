<?php

namespace App\Enums;

enum RequestType: string
{
    case NewProject = 'new_project';
    case Feature = 'feature';
    case Adjustment = 'adjustment';
    case Bugfix = 'bugfix';
    case Onboarding = 'onboarding';
    case Question = 'question';

    /** The YAML file in resources/workflows that runs this type. */
    public function workflow(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::NewProject => 'New project',
            self::Feature => 'Feature',
            self::Adjustment => 'Adjustment',
            self::Bugfix => 'Bugfix',
            self::Onboarding => 'Onboarding',
            self::Question => 'Question',
        };
    }
}
