<?php

namespace EasySwoole\FastDb\Convert;

use DateTime;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;

class ConvertTimestamp extends DateTime implements ConvertBeanInterface
{
    public static function toObject(mixed $data): static
    {
        if (is_string($data)) {
            $trimmed = trim($data);
            if ($trimmed !== '' && preg_match('/^-?\d+$/D', $trimmed) === 1) {
                $data = (int)$trimmed;
            }
        }
        if (is_int($data)) {
            $date = new static();
            $date->setTimestamp($data);
            return $date;
        }

        return static::createFromInterface(ConvertDateTime::toObject($data));
    }

    public function toValue(): int
    {
        return $this->getTimestamp();
    }
}
