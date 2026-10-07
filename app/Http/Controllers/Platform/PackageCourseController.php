<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Course\ManagePackageCourseRequest;
use App\Models\Course;
use App\Models\Package;
use App\Services\CourseEntitlementService;
use Illuminate\Http\RedirectResponse;

class PackageCourseController extends Controller
{
    public function __construct(private readonly CourseEntitlementService $entitlements) {}

    public function store(ManagePackageCourseRequest $request, Package $package, Course $course): RedirectResponse
    {
        $created = $this->entitlements->grant($request->user(), $package, $course);

        return redirect()->back()->with('success', $created
            ? 'Course berhasil ditambahkan ke Package.'
            : 'Course sudah tersedia di Package.');
    }

    public function destroy(ManagePackageCourseRequest $request, Package $package, Course $course): RedirectResponse
    {
        $removed = $this->entitlements->revoke($request->user(), $package, $course);

        return redirect()->back()->with('success', $removed
            ? 'Course berhasil dihapus dari Package.'
            : 'Course tidak terdaftar di Package.');
    }
}
