<?php

namespace App\Services;

use Native\Desktop\Facades\Notification;
use Throwable;

class DesktopNotifier
{
    public function notify(string $title, string $message): void
    {
        if (! config('nativephp-internal.running') || blank(config('nativephp-internal.api_url'))) {
            return;
        }

        try {
            Notification::title($title)->message($message)->show();
        } catch (Throwable) {
            // A desktop notification is optional and must not fail a completed job.
        }
    }
}
