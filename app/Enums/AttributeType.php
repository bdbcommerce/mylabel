<?php

namespace App\Enums;

/**
 * Value type of a catalog spec attribute (product_attributes.type). Where a value is stored in
 * product_attribute_values: select / multiselect / text in value_text (option codes; one row per multiselect
 * value), number and boolean (0/1) in value_number.
 */
enum AttributeType: string
{
    case Text = 'text';
    case Number = 'number';
    case Boolean = 'boolean';
    case Select = 'select';
    case Multiselect = 'multiselect';

    public function storesNumber(): bool
    {
        return in_array($this, [self::Number, self::Boolean], true);
    }

    public function hasOptions(): bool
    {
        return in_array($this, [self::Select, self::Multiselect], true);
    }
}
