<?php

declare(strict_types=1);

namespace App\Domains\Lms\Services;

use App\Domains\Audit\Services\AuditService;
use App\Models\Employee;
use App\Models\LmsActivity;
use App\Models\LmsCourse;
use App\Models\LmsLesson;
use App\Models\LmsScormPackage;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Imports SCORM 1.2/2004 manifests (and Captivate project manifests) using
 * PHP's XML/zip extensions only. No course or lesson is written outside the
 * caller's tenant; a supplied course_id must already belong to that tenant.
 */
class ScormImportService
{
    public function __construct(
        private readonly LmsService $lms,
        private readonly AuditService $audit,
    ) {}

    public function import(UploadedFile $file, ?int $courseId, User $user, Employee $me): LmsScormPackage
    {
        return $this->importPackage($file, $courseId, $user, $me, 'scorm', 'lms.scorm.imported');
    }

    /**
     * Shared lifecycle for SCORM and CAPTIVATE; the caller chooses audit action
     * and manifest dialect so the two imports stay independently attributable.
     */
    public function importPackage(
        UploadedFile $file,
        ?int $courseId,
        User $user,
        Employee $me,
        string $format,
        string $auditAction,
    ): LmsScormPackage {
        abort_unless(in_array($format, ['scorm', 'captivate'], true), 422);
        abort_unless($me->company_id !== null && (int) $me->company_id > 0, 403);

        $maxBytes = max(1, (int) config($format === 'captivate' ? 'lms.captivate.max_mb' : 'lms.scorm.max_mb', 25))
            * 1024 * 1024;
        abort_unless($file->getSize() !== false && $file->getSize() <= $maxBytes, 422, __('Файл слишком большой'));

        $raw = file_get_contents($file->getRealPath() ?: '');
        abort_if($raw === false, 422, __('Не удалось прочитать файл'));

        $xml = $this->manifestXml($file, (string) $raw, $format);
        $manifest = $this->parseManifest($xml, $format);

        $directory = trim((string) config('lms.scorm.upload_path', 'lms/scorm'), '/');
        if ($directory === '') {
            $directory = 'lms/scorm';
        }
        $manifestPath = $directory.'/'.$format.'-'.Str::uuid().'.xml';
        Storage::disk('local')->put($manifestPath, $xml);

        $package = DB::transaction(function () use (
            $courseId, $manifest, $manifestPath, $format, $user, $me, $auditAction,
        ): LmsScormPackage {
            $course = $this->resolveCourse($courseId, $manifest, $user, $me);
            $this->syncLessons($course, $manifest['lessons'], $user, $me);

            $package = LmsScormPackage::updateOrCreate([
                'company_id' => $me->company_id,
                'course_id' => $course->id,
                'manifest_path' => $manifestPath,
            ], [
                'entry_url' => $manifest['entry_url'],
                'version' => $manifest['version'],
            ]);

            LmsActivity::create([
                'company_id' => $me->company_id,
                'course_id' => $course->id,
                'employee_id' => $me->id,
                'type' => $format === 'captivate' ? 'captivate_import' : 'scorm_import',
                'label' => __('Импорт :type: «:title»', [
                    'type' => $format === 'captivate' ? 'CAPTIVATE' : 'SCORM',
                    'title' => $course->title,
                ]),
                'meta' => [
                    'package_id' => (int) $package->id,
                    'lessons' => count($manifest['lessons']),
                    'version' => $manifest['version'],
                ],
                'created_at' => now(),
            ]);

            return $package;
        });

        $this->audit->log($user, $auditAction, 'LmsCourse', (int) $package->course_id, null, [
            'package_id' => (int) $package->id,
            'entry_url' => $package->entry_url,
            'lessons' => count($manifest['lessons']),
        ], null, (int) $me->company_id);

        return $package->load('course');
    }

    /**
     * @return array{title:string,version:?string,entry_url:string,description:?string,lessons:array<int,array{title:string,content:?string,href:?string}>}
     */
    public function parseManifest(string $xml, string $format = 'scorm'): array
    {
        if (preg_match('/<!DOCTYPE|<![^>]*ENTITY/i', $xml) === 1) {
            throw ValidationException::withMessages(['file' => __('XML с DOCTYPE/ENTITY не допускается')]);
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument();
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || $document->documentElement === null) {
            throw ValidationException::withMessages(['file' => __('Некорректный XML манифеста')]);
        }

        $xpath = new DOMXPath($document);
        $isProject = $format === 'captivate'
            && $xpath->query('//*[local-name()="project"]')->length > 0
            && $xpath->query('//*[local-name()="manifest"]')->length === 0;

        if ($isProject) {
            return $this->parseProject($xpath, $document);
        }

        if ($xpath->query('//*[local-name()="manifest"]')->length === 0) {
            throw ValidationException::withMessages(['file' => __('Ожидался манифест imsmanifest.xml')]);
        }

        $title = $this->firstText($xpath, '//*[local-name()="organization"]/*[local-name()="title"]')
            ?? $this->firstText($xpath, '//*[local-name()="metadata"]/*[local-name()="title"]');
        $description = $this->firstText($xpath, '//*[local-name()="metadata"]/*[local-name()="description"]');
        $version = $document->documentElement->getAttribute('version');

        $hrefs = [];
        foreach ($xpath->query('//*[local-name()="resource"]') ?: [] as $resource) {
            $identifier = $resource->getAttribute('identifier');
            $fileHref = $this->firstAttribute($xpath, './/*[local-name()="file"]/@href', $resource);
            $href = $resource->getAttribute('href') ?: ($fileHref ?? '');
            if ($identifier !== '') {
                $hrefs[$identifier] = $href;
            }
        }

        $scoHref = null;
        foreach ($xpath->query('//*[local-name()="resource"]') ?: [] as $resource) {
            $scormType = $resource->getAttribute('scormtype');
            if ($scormType === '') {
                $scormType = $resource->getAttributeNS('http://www.adlnet.org/xsd/adlcp_rootv1p2', 'scormtype');
            }
            if (strtolower($scormType) === 'sco') {
                $identifier = $resource->getAttribute('identifier');
                $scoHref = $hrefs[$identifier] ?? ($resource->getAttribute('href') ?: null);
                break;
            }
        }

        $lessons = [];
        foreach ($xpath->query('//*[local-name()="item"]') ?: [] as $item) {
            $itemTitle = $this->firstAttribute($xpath, './*[local-name()="title"]', $item);
            if ($itemTitle === null || trim($itemTitle) === '') {
                continue;
            }
            $identifierRef = $item->getAttribute('identifierref');
            $href = ($identifierRef !== '' ? ($hrefs[$identifierRef] ?? null) : null)
                ?: $this->firstAttribute($xpath, './/*[local-name()="file"]/@href', $item);
            $lessons[] = [
                'title' => mb_substr(trim($itemTitle), 0, 180),
                'content' => $href ? __('Материал пакета: :href', ['href' => $href]) : null,
                'href' => $href,
            ];
        }

        return [
            'title' => $this->cleanTitle($title, $format),
            'version' => $version !== '' ? mb_substr($version, 0, 32) : '1.2',
            'entry_url' => $scoHref ?: ($lessons[0]['href'] ?? 'index.html'),
            'description' => $description === null ? null : mb_substr($description, 0, 500),
            'lessons' => $lessons,
        ];
    }

    /** @return array<string,mixed> */
    private function parseProject(DOMXPath $xpath, DOMDocument $document): array
    {
        $root = $document->documentElement;
        $title = $root->getAttribute('title');
        if ($title === '') {
            $title = $this->firstText($xpath, '//*[local-name()="project"]/*[local-name()="title"]');
        }

        $lessons = [];
        foreach ($xpath->query('//*[local-name()="item" or local-name()="slide"]') ?: [] as $item) {
            $itemTitle = $item->getAttribute('title');
            if ($itemTitle === '') {
                $itemTitle = $this->firstAttribute($xpath, './*[local-name()="title"]', $item);
            }
            if ($itemTitle === null || trim($itemTitle) === '') {
                continue;
            }
            $href = $item->getAttribute('href') ?: $this->firstAttribute($xpath, './/*[local-name()="file"]/@href', $item);
            $lessons[] = [
                'title' => mb_substr(trim($itemTitle), 0, 180),
                'content' => $href ? __('Слайд CAPTIVATE: :href', ['href' => $href]) : null,
                'href' => $href,
            ];
        }

        return [
            'title' => $this->cleanTitle($title, 'captivate'),
            'version' => $root->getAttribute('version') ?: 'captivate',
            'entry_url' => $root->getAttribute('launch') ?: ($lessons[0]['href'] ?? 'index.html'),
            'description' => null,
            'lessons' => $lessons,
        ];
    }

    private function manifestXml(UploadedFile $file, string $raw, string $format): string
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'zip') {
            return $raw;
        }

        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => __('ZIP не поддерживается этим PHP')]);
        }

        $zip = new ZipArchive();
        if ($zip->open($file->getRealPath() ?: '') !== true) {
            throw ValidationException::withMessages(['file' => __('Некорректный ZIP-архив')]);
        }

        $xml = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $base = strtolower(basename(str_replace('\\', '/', $name)));
            $wanted = $format === 'captivate'
                ? in_array($base, ['imsmanifest.xml', 'project.xml'], true)
                : $base === 'imsmanifest.xml';
            if (! $wanted) {
                continue;
            }
            $entry = $zip->getFromIndex($i);
            $xml = $entry === false ? null : $entry;
            break;
        }
        $zip->close();

        if (! is_string($xml) || $xml === '') {
            throw ValidationException::withMessages(['file' => __('В архиве нет манифеста')]);
        }

        return $xml;
    }

    /** @param array{title:string,version:?string,entry_url:string,description:?string,lessons:array} $manifest */
    private function resolveCourse(?int $courseId, array $manifest, User $user, Employee $me): LmsCourse
    {
        if ($courseId !== null && $courseId > 0) {
            $course = LmsCourse::query()->whereKey($courseId)->first();
            abort_if($course === null, 404);
            $this->lms->assertTenant($me, $course->company_id);
            $course->forceFill([
                'title' => $manifest['title'],
                'summary' => $manifest['description'],
            ])->save();

            return $course;
        }

        $course = $this->lms->createCourse([
            'title' => $manifest['title'],
            'summary' => $manifest['description'],
            'description' => __('Импортировано из манифеста версии :version', ['version' => $manifest['version'] ?? '—']),
            'publish' => true,
        ], $user, $me);

        return $course;
    }

    /**
     * @param  array<int,array{title:string,content:?string,href:?string}>  $lessons
     */
    private function syncLessons(LmsCourse $course, array $lessons, User $user, Employee $me): void
    {
        if ($lessons === []) {
            throw ValidationException::withMessages(['file' => __('В манифесте нет уроков')]);
        }

        foreach ($lessons as $index => $lesson) {
            $existing = LmsLesson::query()
                ->where('company_id', $me->company_id)
                ->where('course_id', $course->id)
                ->where('title', $lesson['title'])
                ->first();

            if ($existing !== null) {
                $existing->forceFill([
                    'summary' => $lesson['content'],
                    'content' => $lesson['content'],
                    'kind' => 'text',
                    'sort_order' => $index + 1,
                    'is_required' => true,
                ])->save();

                continue;
            }

            $this->lms->createLesson($course, [
                'title' => $lesson['title'],
                'summary' => $lesson['content'],
                'content' => $lesson['content'],
                'kind' => 'text',
                'duration_min' => 0,
                'is_required' => true,
            ], $user, $me);
        }
    }

    private function firstText(DOMXPath $xpath, string $query): ?string
    {
        $node = $xpath->query($query)->item(0);

        return $node === null || $node->textContent === '' ? null : trim($node->textContent);
    }

    private function firstAttribute(DOMXPath $xpath, string $query, ?\DOMNode $context = null): ?string
    {
        $node = $xpath->query($query, $context)->item(0);

        return $node === null || $node->nodeValue === null || $node->nodeValue === ''
            ? null
            : trim($node->nodeValue);
    }

    private function cleanTitle(?string $title, string $format): string
    {
        $title = $title === null ? '' : trim(preg_replace('/\s+/u', ' ', strip_tags($title)) ?? $title);

        return mb_substr($title !== '' ? $title : ($format === 'captivate' ? 'CAPTIVATE import' : 'SCORM import'), 0, 180);
    }
}
