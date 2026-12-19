<?php

use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\BacklogController;
use App\Http\Controllers\Api\V1\BoardController;
use App\Http\Controllers\Api\V1\ColumnController;
use App\Http\Controllers\Api\V1\CommentController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\IssueController;
use App\Http\Controllers\Api\V1\IssueListController;
use App\Http\Controllers\Api\V1\IssueTypeController;
use App\Http\Controllers\Api\V1\LabelController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectMemberController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SavedFilterController;
use App\Http\Controllers\Api\V1\SprintController;
use App\Http\Controllers\Api\V1\TimelineController;
use App\Http\Controllers\Api\V1\VersionController;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Http\Middleware\Idempotent;
use App\Http\Middleware\ResolveTokenWorkspace;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['auth:sanctum', ResolveTokenWorkspace::class, 'throttle:api', Idempotent::class, EnsureWorkspaceWritable::class])->group(function () {
    Route::get('projects', [ProjectController::class, 'index']);
    Route::post('projects', [ProjectController::class, 'store']);
    Route::get('projects/{key}', [ProjectController::class, 'show']);
    Route::patch('projects/{key}', [ProjectController::class, 'update']);
    Route::delete('projects/{key}', [ProjectController::class, 'destroy']);

    // 11-R18: a type and its custom fields as JSON Schema.
    Route::get('issue-types/{type}', [IssueTypeController::class, 'show']);

    Route::get('projects/{key}/members', [ProjectMemberController::class, 'index']);
    Route::post('projects/{key}/invitations', [ProjectMemberController::class, 'invite'])->middleware('throttle:invites');
    Route::patch('projects/{key}/members/{email}', [ProjectMemberController::class, 'update']);
    Route::delete('projects/{key}/members/{email}', [ProjectMemberController::class, 'destroy']);

    Route::get('projects/{key}/labels', [LabelController::class, 'index']);
    Route::post('projects/{key}/labels', [LabelController::class, 'store']);
    Route::patch('projects/{key}/labels/{name}', [LabelController::class, 'update']);
    Route::delete('projects/{key}/labels/{name}', [LabelController::class, 'destroy']);

    Route::get('projects/{key}/board', [BoardController::class, 'show']);
    Route::get('projects/{key}/columns', [ColumnController::class, 'index']);
    Route::post('projects/{key}/columns', [ColumnController::class, 'store']);
    Route::patch('projects/{key}/columns/{name}', [ColumnController::class, 'update']);
    Route::delete('projects/{key}/columns/{name}', [ColumnController::class, 'destroy']);

    Route::get('projects/{key}/backlog', [BacklogController::class, 'show']);
    Route::get('projects/{key}/sprints', [SprintController::class, 'index']);
    Route::post('projects/{key}/sprints', [SprintController::class, 'store']);
    Route::get('projects/{key}/sprints/{sprint}', [SprintController::class, 'show']);
    Route::patch('projects/{key}/sprints/{sprint}', [SprintController::class, 'update']);
    Route::delete('projects/{key}/sprints/{sprint}', [SprintController::class, 'destroy']);
    Route::post('projects/{key}/sprints/{sprint}/start', [SprintController::class, 'start']);
    Route::post('projects/{key}/sprints/{sprint}/complete', [SprintController::class, 'complete']);

    Route::get('projects/{key}/versions', [VersionController::class, 'index']);
    Route::post('projects/{key}/versions', [VersionController::class, 'store']);
    Route::get('projects/{key}/versions/{versionRef}', [VersionController::class, 'show']);
    Route::patch('projects/{key}/versions/{versionRef}', [VersionController::class, 'update']);
    Route::post('projects/{key}/versions/{versionRef}/release', [VersionController::class, 'release']);
    Route::get('projects/{key}/versions/{versionRef}/release-notes-sources', [VersionController::class, 'notesSources']);

    Route::get('projects/{key}/issues', [IssueListController::class, 'index']);
    Route::get('projects/{key}/summary', [IssueListController::class, 'summary']);
    Route::get('projects/{key}/reports/{report}', [ReportController::class, 'show']);
    Route::get('projects/{key}/timeline', [TimelineController::class, 'show']);
    Route::get('issues', [IssueListController::class, 'search']);
    Route::get('saved-filters', [SavedFilterController::class, 'index']);
    Route::get('saved-filters/{savedFilter}/issues', [SavedFilterController::class, 'issues'])->whereNumber('savedFilter');
    // 10-R15: read-only; dashboards are written in the web app.
    Route::get('dashboards', [DashboardController::class, 'index']);
    Route::get('dashboards/{dashboard}', [DashboardController::class, 'show'])->whereNumber('dashboard');
    Route::get('me', [MeController::class, 'show']);
    Route::get('me/updates', [MeController::class, 'updates']);
    Route::get('me/issues', [IssueListController::class, 'mine']);

    Route::post('projects/{key}/issues', [IssueController::class, 'store']);
    Route::post('projects/{key}/issues/bulk', [IssueController::class, 'bulkStore']);
    // Before issues/{key} so "bulk" isn't read as an issue key.
    Route::patch('issues/bulk', [IssueController::class, 'bulkUpdate']);
    Route::get('issues/{key}', [IssueController::class, 'show']);
    Route::patch('issues/{key}', [IssueController::class, 'update']);
    Route::delete('issues/{key}', [IssueController::class, 'destroy']);
    Route::get('issues/{key}/activity', [IssueController::class, 'activity']);
    Route::get('issues/{key}/tree', [IssueController::class, 'tree']);
    Route::post('issues/{key}/move', [BoardController::class, 'move']);
    Route::post('issues/{key}/rank', [BacklogController::class, 'rank']);
    Route::post('issues/{key}/clone', [IssueController::class, 'clone']);
    Route::post('issues/{key}/links', [IssueController::class, 'link']);
    Route::delete('issues/{key}/links', [IssueController::class, 'unlink']);
    Route::post('issues/{key}/watchers', [IssueController::class, 'watch']);
    Route::delete('issues/{key}/watchers', [IssueController::class, 'unwatch']);

    Route::post('issues/{key}/attachments', [AttachmentController::class, 'store']);
    Route::get('attachments/{attachment}', [AttachmentController::class, 'show']);

    Route::post('issues/{key}/comments', [CommentController::class, 'store']);
    Route::patch('comments/{comment}', [CommentController::class, 'update']);
    Route::delete('comments/{comment}', [CommentController::class, 'destroy']);
    Route::post('comments/{comment}/reactions', [CommentController::class, 'react']);
    Route::delete('comments/{comment}/reactions', [CommentController::class, 'unreact']);
});
