<?php

declare(strict_types=1);

namespace App\Lms\Services;

use RuntimeException;

/** No code runner slot became free within the wait time; the run did not happen. */
class RunnerBusy extends RuntimeException {}
