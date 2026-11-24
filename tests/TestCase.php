<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Bot en production : aucun test ne doit joindre Telegram, Gmail, Claude ou Google pour de vrai.
        Http::preventStrayRequests();
        foreach (array_keys((array) config('mailboxes.boxes')) as $key) {
            config(["mailboxes.boxes.{$key}.password" => null]); // ni IMAP ni SMTP réels
        }
        config([
            'logging.default' => 'null', // ne pas écrire dans le laravel.log de production
            'services.google_contacts.enabled' => false,
            'assistant.telegram.token' => 'TEST',
            'assistant.telegram.owner_id' => 42,
            'assistant.telegram.webhook_secret' => 'secret-test',
            'assistant.anthropic.key' => 'test',
        ]);
    }
}
