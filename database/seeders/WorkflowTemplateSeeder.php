<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class WorkflowTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $templates = [
            'orders' => [
                'name' => 'Маршрут заказа',
                'description' => 'Направляет заказы от 100 в приоритетную очередь, остальные — в обычную. Порог задаётся в условии по сумме заказа.',
                'nodes' => [
                    'start' => $this->start('check-total', ['order' => ['total' => 150]]),
                    'check-total' => $this->step('condition', 'Проверить сумму', 335, next: ['priority', 'normal']) + [
                        'condition' => [['field' => 'original.order.total', 'operation' => '>=', 'value1' => 100, 'result' => ['priority']]],
                    ],
                    'priority' => $this->step('default-values', 'Приоритетный заказ', 660, 40) + [
                        '_process_options' => ['map' => ['queue' => 'priority']],
                    ],
                    'normal' => $this->step('default-values', 'Обычный заказ', 660, 210) + [
                        '_process_options' => ['map' => ['queue' => 'normal']],
                    ],
                ],
            ],
            'web-leads' => [
                'name' => 'Заявка с сайта в Битрикс24',
                'description' => 'Создаёт лид по имени, почте и комментарию из формы. В блоке отправки выберите HTTP-подключение с базовым URL входящего вебхука Битрикс24.',
                'nodes' => [
                    'start' => $this->start('lead-fields', ['name' => 'Анна', 'email' => 'anna@example.com', 'message' => 'Нужна консультация']),
                    'lead-fields' => $this->step('default-values', 'Подготовить поля лида', 335, next: ['create-lead']) + [
                        '_mapping' => ['original.name' => 'fields.NAME', 'original.email' => 'fields.EMAIL.0.VALUE', 'original.message' => 'fields.COMMENTS'],
                        '_process_options' => ['map' => ['fields.TITLE' => 'Заявка с сайта', 'fields.SOURCE_ID' => 'WEB', 'fields.EMAIL.0.VALUE_TYPE' => 'WORK']],
                    ],
                    'create-lead' => $this->step('send-data', 'Создать лид в Битрикс24', 660) + [
                        '_process_options' => ['method' => 'POST', 'path' => 'crm.lead.add.json'],
                    ],
                ],
            ],
            'payment-alerts' => [
                'name' => 'Уведомление об оплате в Telegram',
                'description' => 'Отправляет номер заказа и сумму в Telegram при статусе оплаты paid. В блоке уведомления укажите чат и токен бота.',
                'nodes' => [
                    'start' => $this->start('check-payment', ['order_id' => 'A-102', 'payment' => ['status' => 'paid', 'amount' => 2490, 'currency' => 'RUB']]),
                    'check-payment' => $this->step('condition', 'Оплата подтверждена?', 335, next: ['notify']) + [
                        'condition' => [['field' => 'original.payment.status', 'operation' => '=', 'value1' => 'paid', 'result' => ['notify']]],
                    ],
                    'notify' => $this->step('telegram-send', 'Сообщить об оплате', 660) + [
                        '_mapping' => ['original.order_id' => 'params.text.order', 'original.payment.amount' => 'params.text.amount', 'original.payment.currency' => 'params.text.currency'],
                        '_process_options' => ['method' => 'sendMessage', 'message_template' => 'Оплачен заказ <b>{{order}}</b> на сумму {{amount}} {{currency}}.'],
                    ],
                ],
            ],
            'support' => [
                'name' => 'Распределение обращений поддержки',
                'description' => 'Назначает очередь и срок первого ответа. Для срочных обращений срок составляет 30 минут, для остальных — 4 часа.',
                'nodes' => [
                    'start' => $this->start('triage', ['ticket' => ['id' => 'T-17', 'subject' => 'Нет доступа к кабинету', 'urgency' => 'high']]),
                    'triage' => $this->step('condition', 'Проверить срочность', 335, next: ['urgent', 'standard']) + [
                        'condition' => [['field' => 'original.ticket.urgency', 'operation' => '=', 'value1' => 'high', 'result' => ['urgent']]],
                    ],
                    'urgent' => $this->step('default-values', 'Срочная поддержка', 660, 40) + [
                        '_mapping' => ['original.ticket' => 'ticket'],
                        '_process_options' => ['map' => ['queue' => 'support-urgent', 'response_minutes' => 30]],
                    ],
                    'standard' => $this->step('default-values', 'Общая поддержка', 660, 210) + [
                        '_mapping' => ['original.ticket' => 'ticket'],
                        '_process_options' => ['map' => ['queue' => 'support', 'response_minutes' => 240]],
                    ],
                ],
            ],
        ];

        $rows = [];
        foreach ($templates as $id => $template) {
            $nodes = [];
            foreach ($template['nodes'] as $key => $node) {
                $nodes[$key] = ['id' => $key] + $node;
            }
            $rows[] = [
                'id' => $id, 'name' => $template['name'], 'description' => $template['description'],
                'nodes' => json_encode($nodes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('workflow_templates')->insertOrIgnore($rows);
    }

    private function start(string $next, array $input): array
    {
        $node = $this->step('start', 'Входные данные', 48, next: [$next]);
        $node['_ui']['inputTemplate'] = json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return $node;
    }

    private function step(string $subsystem, string $label, int $x, int $y = 84, array $next = []): array
    {
        return ['subsystem' => $subsystem, 'next' => $next, '_ui' => ['label' => $label, 'x' => $x, 'y' => $y]];
    }
}
