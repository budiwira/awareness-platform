<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\SubmitCourseCaseStudyRequest;
use App\Models\CourseAssignment;
use App\Services\CourseCaseStudySubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseCaseStudyController extends Controller
{
    public function __construct(private readonly CourseCaseStudySubmissionService $runtime) {}

    public function show(Request $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        return response()->json($this->runtime->projection($request->user(), $courseAssignment, $item));
    }

    public function submit(SubmitCourseCaseStudyRequest $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        return response()->json($this->runtime->submit(
            $request->user(),
            $courseAssignment,
            $item,
            $request->validated('decisions'),
        ));
    }

    public function review(Request $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        return response()->json($this->runtime->review($request->user(), $courseAssignment, $item));
    }
}
