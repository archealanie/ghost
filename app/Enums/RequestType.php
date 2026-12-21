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
    case Setup = 'setup';

    /** The YAML file in resources/workflows that runs this type. */
    public function workflow(): string
    {
        return $this->value;
    }

    /** One fixed step: run options (presets, ticked phases) are for building and do not apply. */
    public function singleStep(): bool
    {
        return $this === self::Question || $this === self::Setup;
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
            self::Setup => 'Local environment',
        };
    }
}
