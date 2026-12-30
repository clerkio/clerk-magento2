<?php

namespace Clerk\Clerk\Test\Unit\Controller\Logger;

use Clerk\Clerk\Test\Unit\AfterResponseSent;
use PHPUnit\Framework\TestCase;

class ClerkLoggerTest extends TestCase
{
    public function testLoggingAfterTheResponseWasSentDoesNotThrow(): void
    {
        // Deferred real-time syncs log after fastcgi_finish_request(); the customer saw
        // "Clerk realtime product sync failed: Warning: Cannot modify header information - headers already sent".
        $logger = AfterResponseSent::clerkLogger();

        $thrown = AfterResponseSent::run(function () use ($logger) {
            $thrown = [];
            foreach (['log', 'error', 'warn'] as $level) {
                try {
                    $logger->$level('Added Products', ['ids' => [1]]);
                } catch (\Throwable $e) {
                    $thrown[] = $level . ': ' . $e->getMessage();
                }
            }
            return $thrown;
        });

        $this->assertSame([], $thrown);
    }
}
