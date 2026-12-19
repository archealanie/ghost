<?php

namespace App\Engines;

use RuntimeException;

/** No engine can take the step right now: all out of quota, over budget, disabled or the wrong kind. */
class NoEngineAvailable extends RuntimeException {}
