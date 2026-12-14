<?php

namespace App\Workflows;

use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

final class StepFailure extends DomainException
{
    public function __construct(public readonly array $output)
    {
        parent::__construct($output['error_message']);
    }

    public static function from(Throwable $exception): self
    {
        if ($exception instanceof self) {
            return $exception;
        }
        $http = $exception instanceof RequestException ? $exception : $exception->getPrevious();
        if ($http instanceof RequestException) {
            $status = $http->response->status();

            return new self(['status_code' => $status, 'body' => mb_scrub(mb_strcut($http->response->body(), 0, 32768)), 'error_message' => "HTTP-запрос завершился с кодом {$status}."]);
        }

        if ($exception instanceof ConnectionException) {
            return new self(['status_code' => 0, 'body' => '', 'error_message' => 'Сервер не подтвердил результат HTTP-запроса.']);
        }

        return new self(['status_code' => 0, 'body' => '', 'error_message' => $exception instanceof DomainException ? $exception->getMessage() : 'Модуль вернул ошибку. Проверьте настройки и входные данные.']);
    }
}
