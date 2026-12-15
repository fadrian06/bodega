<?php
declare(strict_types=1);

namespace App;

final class ApiResponseException extends \RuntimeException
{
    public function __construct(
        public readonly array|string $data,
        public readonly int $status = 200,
        public readonly array $headers = []
    ) {
        parent::__construct();
    }
}