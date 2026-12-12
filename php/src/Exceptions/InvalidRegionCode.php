<?php

namespace Glhd\Regions\Exceptions;

use InvalidArgumentException;

class InvalidRegionCode extends InvalidArgumentException
{
	public function __construct(public string $code)
	{
		parent::__construct("'{$code}' is not a known region code.");
	}
}
