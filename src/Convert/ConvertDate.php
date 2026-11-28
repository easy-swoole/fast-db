<?php

namespace EasySwoole\FastDb\Convert;

use InvalidArgumentException;

class ConvertDate extends ConvertDateTime
{
    public static function toObject(mixed $data): static
    {
        if (is_string($data) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data) === 1) {
            $parsed = static::createFromFormat('!Y-m-d', $data);
            $errors = static::getLastErrors();
            if ($parsed === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
                throw new InvalidArgumentException('Invalid MySQL DATE value: ' . $data);
            }
            return $parsed;
        }

        $date = parent::toObject($data);
        $date->setTime(0, 0, 0, 0);
        return $date;
    }

    public function toValue(): string
    {
        return $this->format('Y-m-d');
    }
}
