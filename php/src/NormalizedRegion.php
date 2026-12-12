<?php

namespace Glhd\Regions;

class NormalizedRegion
{
	public function __construct(
		public ?Region $region,
		public ?FallbackReason $reason,
	) {
	}
}
