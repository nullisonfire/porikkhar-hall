<?php

namespace App\Exceptions;

use Exception;

/**
 * Abort-style typed API error. Rendered by bootstrap/app.php as:
 * { "error": { "code", "message_en", "message_bn", "request_id", ...extra } }
 */
class ApiException extends Exception
{
    /**
     * @param  array<string, mixed>  $extra  Extra keys merged into the error object.
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 400,
        public readonly string $messageEn = 'Something went wrong.',
        public readonly string $messageBn = 'কিছু একটা সমস্যা হয়েছে।',
        public readonly array $extra = [],
    ) {
        parent::__construct($messageEn);
    }

    public static function make(string $code, int $status, string $en, string $bn, array $extra = []): self
    {
        return new self($code, $status, $en, $bn, $extra);
    }
}
