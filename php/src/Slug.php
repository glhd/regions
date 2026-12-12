<?php

namespace Glhd\Regions;

use Normalizer;

/**
 * The one slug function every implementation shares (see spec/api.md). Region slugs,
 * locality keys and lookup keys all go through it, so it must stay byte-for-byte
 * identical across PHP, Go and Rust.
 */
class Slug
{
	/** Letters that NFKD doesn't decompose into ASCII */
	public const array TRANSLITERATIONS = [
		'ß' => 'ss',
		'ẞ' => 'SS',
		'æ' => 'ae',
		'Æ' => 'AE',
		'ø' => 'o',
		'Ø' => 'O',
		'œ' => 'oe',
		'Œ' => 'OE',
		'đ' => 'd',
		'Đ' => 'D',
		'ł' => 'l',
		'Ł' => 'L',
		'þ' => 'th',
		'Þ' => 'TH',
		'ð' => 'd',
		'Ð' => 'D',
		'ı' => 'i',
		'ħ' => 'h',
		'Ħ' => 'H',
	];
	
	public static function make(?string $value): string
	{
		if (null === $value || '' === $value) {
			return '';
		}
		
		$value = strtr($value, static::TRANSLITERATIONS);
		$value = Normalizer::normalize($value, Normalizer::FORM_KD) ?: $value;
		$value = preg_replace('/\p{Mn}+/u', '', $value) ?? $value;
		$value = strtolower($value);
		
		// Apostrophes and periods join their neighbors: "St. John's" is "st-johns", "U.S.A." is "usa"
		$value = str_replace(["'", '’', '‘', 'ʻ', '`', '.'], '', $value);
		$value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? $value;
		
		return trim($value, '-');
	}
}
