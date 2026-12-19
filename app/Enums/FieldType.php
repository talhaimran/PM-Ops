<?php

namespace App\Enums;

/** Spec 7.6 (11-R1): the v1 custom field types. A field's type never changes after creation. */
enum FieldType: string
{
    case ShortText = 'short_text';
    case LongText = 'long_text';
    case Number = 'number';
    case Date = 'date';
    case Select = 'select';
    case MultiSelect = 'multi_select';
    case User = 'user';
    case Checkbox = 'checkbox';
    case Url = 'url';

    /** 11-R1's value limits: the checks (FieldValueService, CustomFieldService::defaultValue) and describe_issue_type's schema read these. */
    public const SHORT_MAX = 255;

    public const LONG_MAX = 20000;

    public const URL_MAX = 2048;

    public const MULTI_MAX = 20;

    /** Numbers run from -NUMBER_MAX to NUMBER_MAX with up to NUMBER_DECIMALS decimals (decimal(20,4)). */
    public const NUMBER_MAX = 999999999999999;

    public const NUMBER_DECIMALS = 4;

    public function hasOptions(): bool
    {
        return $this === self::Select || $this === self::MultiSelect;
    }

    /** 11-R9: kinds a board card can show. */
    public function fitsOnCard(): bool
    {
        return in_array($this, [self::Select, self::MultiSelect, self::User, self::Date, self::Number, self::Checkbox], true);
    }

    /** 11-R9: kinds that take a default. */
    public function takesDefault(): bool
    {
        return in_array($this, [self::Select, self::MultiSelect, self::Checkbox, self::Number, self::ShortText], true);
    }
}
