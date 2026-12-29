<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use RuntimeException;

/** Something the model can read and act on: a wrong argument, a missing file, text that was not found. */
final class ToolException extends RuntimeException {}
