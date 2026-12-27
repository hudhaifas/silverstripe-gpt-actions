<?php

namespace GptActions\Mcp;

/**
 * Checks a call's arguments against the tool's own parameters (its describe()) before the tool runs, so no tool has to: no
 * unknown name, every required one, each value of its type and within its enum, range and length. No Silverstripe dependency.
 */
class Arguments
{
    /** The arguments as checked: an ID sent as "12" is 12, and an option in another case is in the tool's own */
    public static function check(array $parameters, array $values, string $at = ''): array
    {
        foreach ($parameters as $name => $spec) {
            if (($spec['required'] ?? false) === true && !array_key_exists($name, $values)) {
                throw new ToolException("Missing {$at}{$name}.");
            }
        }
        foreach ($values as $name => $value) {
            if (!isset($parameters[$name])) {
                throw new ToolException("Unknown argument {$at}{$name}.");
            }
            $values[$name] = self::value($parameters[$name], $value, $at . $name);
        }

        return $values;
    }

    private static function value(array $spec, $value, string $at)
    {
        $types = (array) ($spec['type'] ?? 'string');
        if ($value === null) {
            if (in_array('null', $types, true)) {
                return null;
            }
            throw new ToolException("{$at} may not be null.");
        }
        $type = current(array_diff($types, ['null']));
        if ($type === 'integer' && is_string($value) && preg_match('/^-?\d{1,18}$/', $value)) {
            $value = (int) $value;
        }
        if (isset($spec['enum']) && is_string($value)) {
            foreach ($spec['enum'] as $option) {
                if (is_string($option) && strcasecmp($option, $value) === 0) {
                    $value = $option;
                }
            }
        }
        $ok = match ($type) {
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            default => is_string($value),
        };
        if (!$ok
            || isset($spec['enum']) && !in_array($value, $spec['enum'], true)
            || isset($spec['minimum']) && $value < $spec['minimum']
            || isset($spec['maximum']) && $value > $spec['maximum']
            || isset($spec['minLength']) && mb_strlen($value) < $spec['minLength']
            || isset($spec['maxLength']) && mb_strlen($value) > $spec['maxLength']) {
            throw new ToolException("{$at} is not valid (" . self::expected($spec, $type) . ').');
        }
        if ($type === 'array') {
            if (count($value) < ($spec['minItems'] ?? 0) || isset($spec['maxItems']) && count($value) > $spec['maxItems']) {
                throw new ToolException("{$at} has too few or too many items.");
            }
            foreach (isset($spec['items']) ? $value : [] as $i => $item) {
                $value[$i] = self::value($spec['items'], $item, "{$at}[{$i}]");
            }
        }
        if ($type === 'object' && isset($spec['properties'])) {
            $properties = $spec['properties'];
            // true says that the object itself is required, and a list which of its properties are
            foreach (is_array($spec['required'] ?? null) ? $spec['required'] : [] as $name) {
                $properties[$name]['required'] = true;
            }
            $value = self::check($properties, $value, $at . '.');
        }

        return $value;
    }

    /** What the value should be, so the assistant can send it again right */
    private static function expected(array $spec, string $type): string
    {
        if (isset($spec['enum'])) {
            return 'one of ' . implode(', ', $spec['enum']);
        }
        $limits = [];
        foreach (['minimum' => 'at least', 'maximum' => 'at most', 'minLength' => 'at least', 'maxLength' => 'at most'] as $key => $words) {
            if (isset($spec[$key])) {
                $limits[] = "{$words} {$spec[$key]}" . (str_ends_with($key, 'Length') ? ' characters' : '');
            }
        }

        return implode(', ', [$type, ...$limits]);
    }
}
