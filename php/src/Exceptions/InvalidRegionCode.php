<?php

namespace Glhd\Regions\Exceptions;

use InvalidArgumentException;

class InvalidRegionCode extends InvalidArgumentException
{
	public function __construct(public string $region_code)
	{
		parent::__construct("'{$region_code}' is not a known region code.");
	}
}
