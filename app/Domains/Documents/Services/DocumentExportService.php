<?php

declare(strict_types=1);

namespace App\Domains\Documents\Services;

use App\Models\Document;
use LogicException;
use ZipArchive;

/**
 * DOC-02: экспорт документа в DOCX (реальный .docx через ZipArchive, без
 * внешних библиотек) и печатная HTML-версия (сохраняется как PDF через
 * печать браузера — серверный PDF-рендерер в проекте не используется).
 *
 * Файл содержит таблицу полей (метаданные/связи) и текст тела.
 */
class DocumentExportService
{
    public function buildDocx(Document $document): string
    {
        $document->loadMissing(['category', 'author', 'folder', 'tags', 'crmClient', 'crmDeal', 'project', 'currentVersion']);

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        if ($tmp === false) {
            throw new LogicException(__('Не удалось создать временный файл'));
        }

        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new LogicException(__('Не удалось собрать DOCX'));
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('word/_rels/document.xml.rels', $this->documentRels());
        $zip->addFromString('word/document.xml', $this->documentXml($document));
        $zip->close();

        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        if ($bytes === '') {
            throw new LogicException(__('DOCX получился пустым'));
        }

        return $bytes;
    }

    protected function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    protected function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>';
    }

    protected function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';
    }

    protected function documentRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>';
    }

    protected function documentXml(Document $document): string
    {
        $body = '';

        // Заголовок
        $body .= '<w:p><w:r><w:rPr><w:b/><w:sz w:val="32"/></w:rPr><w:t xml:space="preserve">'
            .$this->esc((string) $document->title).'</w:t></w:r></w:p>';

        $subtitle = trim(($document->document_number ?? '').' · '.($document->category?->name ?? ''));
        if ($subtitle !== '') {
            $body .= '<w:p><w:r><w:rPr><w:i/><w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">'
                .$this->esc($subtitle).'</w:t></w:r></w:p>';
        }

        // Таблица полей
        $rows = [
            [__('Номер'), (string) ($document->document_number ?? '')],
            [__('Рег. номер'), (string) ($document->reg_number ?? '—')],
            [__('Категория'), (string) ($document->category?->name ?? '—')],
            [__('Папка'), (string) ($document->folder?->name ?? '—')],
            [__('Теги'), $document->tags->pluck('name')->implode(', ') ?: '—'],
            [__('Автор'), trim(($document->author?->last_name ?? '').' '.($document->author?->first_name ?? '')) ?: '—'],
            [__('Статус'), (string) ($document->status?->value ?? '')],
            [__('Конфиденциальность'), (string) ($document->confidentiality?->value ?? '')],
            [__('Клиент CRM'), (string) ($document->crmClient?->name ?? '—')],
            [__('Сделка CRM'), (string) ($document->crmDeal?->title ?? '—')],
            [__('Проект'), (string) ($document->project?->name ?? '—')],
            [__('Создан'), (string) ($document->created_at?->format('d.m.Y H:i') ?? '—')],
            [__('Обновлён'), (string) ($document->updated_at?->format('d.m.Y H:i') ?? '—')],
        ];

        $body .= '<w:tbl>'
            .'<w:tblPr><w:tblBorders>'
            .'<w:top w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            .'<w:left w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            .'<w:bottom w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            .'<w:right w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            .'<w:insideH w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            .'<w:insideV w:val="single" w:sz="4" w:space="0" w:color="999999"/>'
            .'</w:tblBorders></w:tblPr>';

        foreach ($rows as [$label, $value]) {
            $body .= '<w:tr>'
                .'<w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">'.$this->esc($label).'</w:t></w:r></w:p></w:tc>'
                .'<w:tc><w:p><w:r><w:t xml:space="preserve">'.$this->esc($value).'</w:t></w:r></w:p></w:tc>'
                .'</w:tr>';
        }
        $body .= '</w:tbl>';

        // Тело документа
        $text = $this->plainBody($document);
        if ($text !== '') {
            $body .= '<w:p/>';
            foreach (preg_split('/\r?\n/', $text) as $line) {
                $body .= '<w:p><w:r><w:t xml:space="preserve">'.$this->esc($line).'</w:t></w:r></w:p>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body>'.$body.'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:body>'
            .'</w:document>';
    }

    protected function plainBody(Document $document): string
    {
        $body = (string) ($document->body ?? '');
        if ($body === '') {
            $version = $document->currentVersion;
            if ($version !== null && $version->file_name !== null) {
                return __('Файл: ').$version->file_name;
            }

            return '';
        }

        // Если тело — HTML, снимаем теги, сохраняя переносы строк
        $body = str_ireplace(['<br>', '<br/>', '<br />'], "\n", $body);
        $body = strip_tags($body);
        $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($body);
    }
}
