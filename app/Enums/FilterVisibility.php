<?php

namespace App\Enums;

/** 4-R11: a saved filter is its owner's, or shared with everyone who has one project. */
enum FilterVisibility: string
{
    case Private = 'private';
    case Project = 'project';
}
