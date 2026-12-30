<?php

declare (strict_types=1);
namespace FuseWPVendor\Carbon\Doctrine;

use FuseWPVendor\Carbon\Carbon;
use DateTime;
use FuseWPVendor\Doctrine\DBAL\Platforms\AbstractPlatform;
use FuseWPVendor\Doctrine\DBAL\Types\VarDateTimeType;
class DateTimeType extends VarDateTimeType implements CarbonDoctrineType
{
    /** @use CarbonTypeConverter<Carbon> */
    use CarbonTypeConverter;
    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Carbon
    {
        return $this->doConvertToPHPValue($value);
    }
}
