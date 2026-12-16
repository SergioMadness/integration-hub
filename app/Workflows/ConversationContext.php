<?php

namespace App\Workflows;

use Closure;
use DomainException;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;
use Throwable;

class ConversationContext
{
    public const READ = 'read-context';

    public const SAVE = 'save-context';

    private array $state = [];

    private bool $changed = false;

    private ?PDO $session = null;

    public function __construct(private readonly ?string $id = null, private readonly ?string $flowId = null) {}

    public static function forRun(Flow $flow, WorkflowGraph $graph, array $input): ?self
    {
        if (! array_intersect([self::READ, self::SAVE], array_column($graph->nodes, 'subsystem'))) {
            return null;
        }

        return self::forInput($flow, $input);
    }

    public static function forInput(Flow $flow, array $input): self
    {
        $chat = $input['chat_id'] ?? data_get($input, 'message.chat.id') ?? data_get($input, 'callback_query.message.chat.id');
        $bot = array_key_exists('bot_id', $input) ? self::identifier($input['bot_id'], 'bot_id') : null;
        $key = [$flow->owner_id, $flow->id, $bot, self::identifier($chat, 'chat_id')];

        return new self(hash('sha256', json_encode($key, JSON_THROW_ON_ERROR)), $flow->id);
    }

    private static function identifier(mixed $value, string $field): string
    {
        if (! is_int($value) && (! is_string($value) || trim($value) === '')) {
            throw ValidationException::withMessages(['input' => "Для контекста диалога передайте строку или целое число в поле {$field}."]);
        }

        return (string) $value;
    }

    /** Hold the conversation lock across external calls, without holding a database transaction. */
    public function withTurn(Closure $execute): array
    {
        $release = $this->lock();
        try {
            $stored = DB::table('workflow_conversations')->useWritePdo()->where('id', $this->id)->value('state');
            $this->state = $stored === null ? [] : json_decode(Crypt::decryptString($stored), true, flags: JSON_THROW_ON_ERROR);

            return $execute();
        } finally {
            try {
                $release();
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function lock(): Closure
    {
        $connection = DB::connection();
        if ($connection->getDriverName() === 'sqlite') {
            $database = $connection->selectFromWriteConnection('pragma database_list')[0]->file;
            if ($database === '') {
                return static fn () => null;
            }
            $file = new LockableFile($database.'.conversation-locks/'.$this->id, 'c+');
            $file->getExclusiveLock(true);

            return $file->close(...);
        }

        [$acquire, $release] = match ($connection->getDriverName()) {
            'pgsql' => ['select pg_advisory_lock(hashtextextended(?, 0))', 'select pg_advisory_unlock(hashtextextended(?, 0))'],
            'mysql', 'mariadb' => ['select get_lock(?, 300)', 'select release_lock(?)'],
            default => throw new DomainException('Для контекста диалога требуется PostgreSQL, MySQL или SQLite.'),
        };
        $this->session = $connection->getPdo();
        $statement = $this->session->prepare($acquire);
        $statement->execute([$this->id]);
        if ($connection->getDriverName() !== 'pgsql' && (int) $statement->fetchColumn() !== 1) {
            throw new DomainException('Истекло время ожидания предыдущего сообщения диалога.');
        }

        return fn () => $this->session->prepare($release)->execute([$this->id]);
    }

    public function apply(string $operation, array $payload): array
    {
        if ($operation === self::SAVE) {
            $fields = $payload['state'] ?? null;
            if ($fields instanceof \stdClass) {
                $fields = (array) $fields;
            }
            if (! is_array($fields) || ($fields !== [] && array_is_list($fields))) {
                throw new DomainException('Сопоставьте сохраняемые поля с объектом state, например со state.stage.');
            }
            $this->state = array_replace($this->state, $fields);
            $this->changed = true;
        }

        return ['state' => $this->state ?: new \stdClass];
    }

    public function commit(): void
    {
        // Laravel can reconnect between steps. A replacement session no longer owns the lock.
        if ($this->session !== null && DB::connection()->getPdo() !== $this->session) {
            throw new DomainException('Соединение с базой изменилось во время обработки диалога.');
        }
        if ($this->changed) {
            DB::table('workflow_conversations')->upsert([
                'id' => $this->id, 'flow_id' => $this->flowId,
                'state' => Crypt::encryptString(json_encode($this->state, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
                'created_at' => now(), 'updated_at' => now(),
            ], ['id'], ['state', 'updated_at']);
            $this->changed = false;
        }
    }
}
