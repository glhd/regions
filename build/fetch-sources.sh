#!/usr/bin/env bash
# Download the CLDR and GeoNames files the build reads into a sources directory.
set -euo pipefail

sources="${1:-$(dirname "$0")/../.sources}"
cldr_ref="${CLDR_REF:-main}"
cldr="https://raw.githubusercontent.com/unicode-org/cldr-json/${cldr_ref}/cldr-json"
geonames="https://download.geonames.org/export/dump"

mkdir -p "$sources/cldr" "$sources/geonames"

curl -sSfL -o "$sources/cldr/aliases.json" "$cldr/cldr-core/supplemental/aliases.json"
curl -sSfL -o "$sources/cldr/subdivisionContainment.json" "$cldr/cldr-core/supplemental/subdivisionContainment.json"
curl -sSfL -o "$sources/cldr/subdivisions-en.json" "$cldr/cldr-subdivisions-full/subdivisions/en/en.json"
curl -sSfL -o "$sources/cldr/territories-en.json" "$cldr/cldr-localenames-full/main/en/territories.json"

for file in admin1CodesASCII.txt admin2Codes.txt; do
	curl -sSfL -o "$sources/geonames/$file" "$geonames/$file"
done

for country in US CA PR GU VI AS MP UM; do
	curl -sSfL -o "$sources/geonames/$country.zip" "$geonames/$country.zip"
	unzip -oq "$sources/geonames/$country.zip" "$country.txt" -d "$sources/geonames"
	rm "$sources/geonames/$country.zip"
done

# Postal codes name the places addresses use, which helps decide who gets a shared name
mkdir -p "$sources/geonames/postal"

for file in US.zip:US.txt CA_full.csv.zip:CA_full.txt; do
	curl -sSfL -o "$sources/geonames/postal/${file%%:*}" "https://download.geonames.org/export/zip/${file%%:*}"
	unzip -oq "$sources/geonames/postal/${file%%:*}" "${file##*:}" -d "$sources/geonames/postal"
	rm "$sources/geonames/postal/${file%%:*}"
done
