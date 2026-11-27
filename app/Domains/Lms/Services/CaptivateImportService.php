<?php

declare(strict_types=1);

namespace App\Domains\Lms\Services;

use App\Models\Employee;
use App\Models\LmsScormPackage;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * Adobe CAPTIVATE projects are imported through the same tenant-checked
 * lifecycle as SCORM; a published imsmanifest.xml or a project.xml with
 * <project>/<item title="…"> is accepted. The audit action is distinct so the
 * two import channels remain distinguishable.
 */
class CaptivateImportService
{
    public function __construct(private readonly ScormImportService $scorm) {}

    public function import(UploadedFile $file, ?int $courseId, User $user, Employee $me): LmsScormPackage
    {
        return $this->scorm->importPackage(
            $file,
            $courseId,
            $user,
            $me,
            'captivate',
            'lms.captivate.imported',
        );
    }
}
