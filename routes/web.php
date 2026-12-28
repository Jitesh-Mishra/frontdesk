<?php

use App\Http\Controllers\GhlWebhookController;
use App\Http\Controllers\SlackCommandController;
use App\Http\Middleware\VerifyGhlWebhook;
use App\Http\Middleware\VerifySlackRequest;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// GHL workflows send events here.
Route::post('/webhooks/ghl', GhlWebhookController::class)
    ->middleware(VerifyGhlWebhook::class);

// Every Slack slash command points here.
Route::post('/slack/commands', SlackCommandController::class)
    ->middleware(VerifySlackRequest::class);
