<?php

namespace App\Services\Ghl;

use RuntimeException;

/**
 * A GHL action failed. The message is shown in Slack, so it must be readable
 * and must never contain tokens or URLs.
 */
class GhlException extends RuntimeException {}
