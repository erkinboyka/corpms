<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Models\DocumentCategory;
use App\Models\Employee;

/** Server-owned form contracts for AI drafts; never hydrate fields from prompt. */
final class FormSchemaRegistry
{
    /** @return array<string, array<string, mixed>> */
    public function documentCreate(): array
    {
        return [
            'title' => ['type' => 'string', 'required' => true, 'max' => 255, 'label' => __('Название документа')],
            'body' => ['type' => 'string', 'required' => false, 'max' => 50000, 'label' => __('Текст документа')],
            'confidentiality' => ['type' => 'enum', 'required' => false, 'values' => ['public', 'internal', 'confidential', 'secret'], 'default' => 'internal', 'label' => __('Конфиденциальность')],
        ];
    }

    /** @param array<string, mixed> $input @return array{title:string,body:?string,confidentiality:string,category_id:?int} */
    public function documentDraft(Employee $actor, array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('Document title is required.');
        }

        $body = isset($input['body']) ? trim((string) $input['body']) : null;
        $confidentiality = (string) ($input['confidentiality'] ?? 'internal');
        $fields = $this->documentCreate();
        $categoryId = isset($input['category_id']) ? (int) $input['category_id'] : null;
        if ($categoryId !== null && $categoryId > 0 && ! DocumentCategory::query()->whereKey($categoryId)->where('is_active', true)->exists()) {
            $categoryId = null;
        }

        return [
            'title' => mb_substr($title, 0, (int) $fields['title']['max']),
            'body' => $body === null || $body === '' ? null : mb_substr($body, 0, (int) $fields['body']['max']),
            'confidentiality' => in_array($confidentiality, $fields['confidentiality']['values'], true) ? $confidentiality : 'internal',
            'category_id' => $categoryId !== null && $categoryId > 0 ? $categoryId : null,
        ];
    }
}
