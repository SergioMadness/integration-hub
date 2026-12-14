<?php

namespace App\Workflows\Imports;

use Illuminate\Validation\ValidationException;

final class ImportedWorkflow
{
    public const PLACEHOLDER = 'import-step';

    public array $nodes = [];

    private array $ids = [];

    public function __construct(public readonly string $name) {}

    public static function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    public static function title(mixed $name, string $fallback): string
    {
        $name = is_string($name) ? trim(str_replace("\0", '', $name)) : '';

        return $name !== '' ? mb_substr($name, 0, 255) : $fallback;
    }

    public static function nodeList(mixed $list): array
    {
        if (! is_array($list) || ! array_is_list($list) || count($list) < 1 || count($list) > 200) {
            self::fail('В файле должен быть один процесс, содержащий от 1 до 200 блоков.');
        }

        return $list;
    }

    public function add(mixed $key, mixed $label, mixed $type, mixed $x, mixed $y): string
    {
        if ((! is_string($key) && ! is_int($key)) || trim((string) $key) === '' || isset($this->ids[$key])
            || ! is_string($type) || trim($type) === '') {
            self::fail('У каждого блока должны быть тип и уникальный идентификатор или имя.');
        }
        $index = count($this->nodes);
        $id = 'step-'.($index + 1);
        $this->ids[$key] = $id;
        $this->nodes[$id] = [
            'id' => $id, 'subsystem' => self::PLACEHOLDER, 'next' => [], 'condition' => [],
            '_ui' => [
                'label' => self::title($label, $type),
                'x' => is_numeric($x) && is_finite((float) $x) ? (float) $x : 48 + $index * 280,
                'y' => is_numeric($y) && is_finite((float) $y) ? (float) $y : 84,
                'importReview' => "Выберите операцию для блока «{$type}» и настройте её параметры.",
            ],
        ];

        return $id;
    }

    public function id(mixed $key): string
    {
        if ((! is_string($key) && ! is_int($key)) || ! isset($this->ids[$key])) {
            self::fail('Связь или ссылка на поле указывает на отсутствующий блок.');
        }

        return $this->ids[$key];
    }

    public function operation(string $id, string $type, array $options = [], ?string $review = null): void
    {
        $node = &$this->nodes[$id];
        $node['subsystem'] = $type;
        $node['_process_options'] = $options;
        if ($review === null) {
            unset($node['_ui']['importReview']);
        } else {
            $node['_ui']['importReview'] = $review;
        }
    }

    public function connect(string $from, string $to, ?array $rule = null): void
    {
        $node = &$this->nodes[$from];
        if (in_array($to, $node['next'], true)) {
            self::fail("Несколько выходов блока «{$node['_ui']['label']}» ведут к одному блоку. Разделите эти переходы.");
        }
        if ($rule === null && count($node['next']) > count($node['condition'])) {
            self::fail("Блок «{$node['_ui']['label']}» запускает параллельные ветки. Для импорта нужен один безусловный выход.");
        }
        $node['next'][] = $to;
        if ($rule !== null) {
            $node['condition'][] = $rule + ['result' => [$to]];
        }
    }

    public function http(string $id, array $settings): void
    {
        $options = [];
        $method = $settings['method'] ?? 'GET';
        if (is_string($method) && in_array(strtoupper($method), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $options['method'] = strtoupper($method);
        }
        $url = $settings['url'] ?? null;
        if (is_string($url) && filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            && ! strpbrk($url, '{}') && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_QUERY) === null && parse_url($url, PHP_URL_FRAGMENT) === null) {
            $options['url'] = $url;
        }
        $this->operation($id, 'send-data', $options, 'Проверьте URL и метод, выберите подключение и настройте передачу полей запроса. Заголовки, авторизация и тело из файла требуют ручной настройки.');
    }
}
