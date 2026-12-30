<?php

namespace Clerk\Clerk\Test\Unit;

use Clerk\Clerk\Controller\Logger\ClerkLogger;
use ReflectionClass;

/**
 * Runs code the way deferred syncs run on PHP-FPM: after fastcgi_finish_request(), when headers are already sent,
 * under Magento's error handler, which turns every warning into an exception.
 */
class AfterResponseSent
{
    /**
     * @param callable $code
     * @return mixed
     */
    public static function run(callable $code)
    {
        if (!headers_sent()) {
            // In CLI, any output marks the headers as sent, like fastcgi_finish_request() does on PHP-FPM.
            echo "\n";
        }
        // Same as Magento\Framework\App\ErrorHandler::handler.
        set_error_handler(static function ($errorNo, $errorStr, $errorFile, $errorLine) {
            if (($errorNo & error_reporting()) === 0) {
                return false;
            }
            throw new \Exception('Warning: ' . $errorStr . ' in ' . $errorFile . ' on line ' . $errorLine);
        });
        try {
            return $code();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The real Clerk logger with logging switched off, as on most shops.
     *
     * @return ClerkLogger
     */
    public static function clerkLogger()
    {
        $logger = (new ReflectionClass(ClerkLogger::class))->newInstanceWithoutConstructor();
        $set = static function ($object, $name, $value) {
            $property = new \ReflectionProperty(ClerkLogger::class, $name);
            $property->setAccessible(true);
            $property->setValue($object, $value);
        };
        $set($logger, '_product_metadata', new class {
            public function getVersion()
            {
                return '2.4.7';
            }
        });
        $set($logger, 'moduleList', new class {
            public function getOne($name)
            {
                return ['setup_version' => '4.9.3'];
            }
        });
        $set($logger, 'Enabled', '0');
        return $logger;
    }
}
