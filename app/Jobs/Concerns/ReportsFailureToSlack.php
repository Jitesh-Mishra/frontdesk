<?php

namespace App\Jobs\Concerns;

use App\Services\Ghl\GhlException;
use App\Services\Slack\SlackClient;
use Throwable;

/**
 * Tells the person who ran a slash command that the job failed. Jobs using it
 * need a $responseUrl property. Laravel calls failed() once a job has used up
 * its attempts.
 */
trait ReportsFailureToSlack
{
    public function failed(?Throwable $exception): void
    {
        // Only GhlException messages are written for users. Anything else may
        // contain internal details, so show a generic message.
        $reason = $exception instanceof GhlException
            ? $exception->getMessage()
            : 'Unexpected error. Check GHL before trying again, and see storage/logs/laravel.log.';

        app(SlackClient::class)->respond($this->responseUrl, 'Failed: '.SlackClient::escape($reason));
    }
}
