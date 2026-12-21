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

    /**
     * Owner ruling on 11-R1: a number has at most NUMBER_DIGITS digits, at most NUMBER_DECIMALS of them after the point,
     * not counting leading zeros or trailing zeros after the point (0012.50 is 12.5: three digits). 15 digits always
     * survive a float (and JSON) exactly, so a value reads back as it was written.
     */
    public const NUMBER_DIGITS = 15;

    public const NUMBER_DECIMALS = 4;

    public const NUMBER_MAX = 999999999999999;

    public const NUMBER_RULE = 'at most 15 digits, up to 4 after the point';

    public function hasOptions(): bool
    {
        return $this === self::Select || $this === self::MultiSelect;
    }

    /** 11-R9: kinds a board card can show. */
    public function fitsOnCard(): bool
    {
        return in_array($this, [self::Select, self::MultiSelect, self::User, self::Date, self::Number, self::Checkbox], true);
    }

    /** 11-R14: kinds a filter takes (text and URL fields aren't filters). */
    public function filterable(): bool
    {
        return $this->fitsOnCard();
    }

    /** 11-R14: kinds a sort takes (a multi-select has no one value to sort by). */
    public function sortable(): bool
    {
        return $this->filterable() && $this !== self::MultiSelect;
    }

    /** As messages name it: "multi-select", "short text", "URL". */
    public function label(): string
    {
        return match ($this) {
            self::MultiSelect => 'multi-select',
            self::Url => 'URL',
            default => str_replace('_', ' ', $this->value),
        };
    }

    /** 11-R9: kinds that take a default. */
    public function takesDefault(): bool
    {
        return in_array($this, [self::Select, self::MultiSelect, self::Checkbox, self::Number, self::ShortText], true);
    }
}
