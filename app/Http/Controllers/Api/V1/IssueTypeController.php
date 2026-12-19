<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\IssueTypeResource;
use App\Services\CurrentWorkspace;
use App\Services\IssueTypeService;
use Illuminate\Validation\ValidationException;

class IssueTypeController extends Controller
{
    public function __construct(private IssueTypeService $types, private CurrentWorkspace $current) {}

    /** 11-R18: an issue type (name or built-in key, any case) with its custom fields as a JSON Schema. */
    public function show(string $type): IssueTypeResource
    {
        try {
            return new IssueTypeResource($this->types->resolve($this->current->get(), $type));
        } catch (ValidationException $e) {
            throw $e->status(404);
        }
    }
}
