<?php

namespace App\Http\Controllers;

use App\Workflows\Imports\DifyImport;
use App\Workflows\Imports\ImportedWorkflow;
use App\Workflows\Imports\N8nImport;
use App\Workflows\WorkflowDefinitions;
use App\Workflows\WorkflowPublications;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use JsonException;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class WorkflowImportController extends Controller
{
    public function create(): View
    {
        return view('flows.import');
    }

    public function store(Request $request, WorkflowPublications $publications, WorkflowDefinitions $definitions): RedirectResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:1024', 'extensions:json,yml,yaml']], [
            'file.required' => 'Выберите файл процесса.',
            'file.max' => 'Размер файла должен быть до 1 МиБ.',
            'file.extensions' => 'Выберите JSON из n8n или YAML из Dify.',
        ]);
        $file = $data['file'];
        $content = $file->get();
        if (! is_string($content) || ! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            ImportedWorkflow::fail('Сохраните файл процесса в кодировке UTF-8.');
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        try {
            $document = strtolower($file->getClientOriginalExtension()) === 'json'
                ? json_decode($content, true, 64, JSON_THROW_ON_ERROR)
                : Yaml::parse($content, Yaml::PARSE_EXCEPTION_ON_ALIAS | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE, maxNestingLevel: 64);
            json_encode($document, JSON_THROW_ON_ERROR);
        } catch (JsonException|ParseException) {
            ImportedWorkflow::fail('Не удалось прочитать файл. Проверьте синтаксис JSON или YAML и используйте экспорт без YAML-ссылок.');
        }
        if (! is_array($document)) {
            ImportedWorkflow::fail('Загрузите экспорт одного процесса Dify или n8n.');
        }
        $fallback = ImportedWorkflow::title(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 'Импортированный процесс');
        $import = isset($document['workflow'])
            ? (new DifyImport)->convert($document, $fallback)
            : (new N8nImport)->convert($document, $fallback);
        $catalog = $definitions->catalog();
        $review = 0;
        foreach ($import->nodes as &$node) {
            if ($node['subsystem'] !== ImportedWorkflow::PLACEHOLDER && ! isset($catalog[$node['subsystem']])) {
                $node['_ui']['importReview'] = 'Операция «'.$node['subsystem'].'» недоступна в этой установке. Выберите замену.';
                $node['subsystem'] = ImportedWorkflow::PLACEHOLDER;
                unset($node['_process_options']);
            }
            if (isset($node['_ui']['importReview'])) {
                $review++;
            }
        }
        unset($node);
        if (strlen(json_encode($import->nodes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 1048576) {
            ImportedWorkflow::fail('Преобразованная схема превышает лимит редактора в 1 МиБ.');
        }
        $flow = new Flow;
        $flow->owner_id = $request->user()->uuid;
        $flow = $publications->save($flow, $import->nodes, [
            'name' => $import->name, 'is_active' => false, 'is_default' => false,
        ], false, null);

        $message = 'Процесс импортирован в черновик.';
        if ($review > 0) {
            $message .= " Блоков для ручной настройки: {$review}. Они отмечены на схеме.";
        }

        return to_route('flows.edit', $flow->id)->with('success', $message);
    }
}
