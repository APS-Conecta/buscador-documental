<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Search;

use RuntimeException;

/**
 * Query-time expansion of the APS acronym dictionary (S4 design section 4). For a query it returns extra plain phrases and,
 * for each, the folded query words that phrase stands for, and the folded words the query asks for with the negated spans left
 * out; the caller builds the tsquery, so no tsquery operator text is ever built here. Ambiguous keys are never expanded and an
 * ambiguous key's expansion never adds the key.
 */
final class Glossary {
	public const MAX_ALTERNATIVES = 5;
	private const FOLD = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
		'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'û' => 'u', 'ç' => 'c'];

	/** @var array<string, list<array{0: list<string>, 1: string}>> first token of a key => [key tokens, expansion] */
	private array $byKey = [];
	/** @var array<string, list<array{0: list<string>, 1: string}>> first token of an expansion => [expansion tokens, key] */
	private array $byExpansion = [];

	/** @param list<array{key: string, expansion: string, ambiguous: bool}> $entries */
	public function __construct(array $entries) {
		$ambiguousKeys = [];
		$ambiguousExpansions = [];
		foreach ($entries as $e) {
			if ($e['ambiguous']) {
				$ambiguousKeys[$e['key']] = true;
				$ambiguousExpansions[$e['expansion']] = true;
			}
		}
		foreach ($entries as $e) {
			if ($e['ambiguous'] || isset($ambiguousKeys[$e['key']])) {
				continue;
			}
			$k = explode(' ', $e['key']);
			$x = explode(' ', $e['expansion']);
			$this->byKey[$k[0]][] = [$k, $e['expansion']];
			// A one-word expansion ("enfermera") is an ordinary word: typing it must not add the acronym back.
			if (count($x) >= 2 && !isset($ambiguousExpansions[$e['expansion']])) {
				$this->byExpansion[$x[0]][] = [$x, $e['key']];
			}
		}
	}

	public static function fromFile(string $path): self {
		$raw = @file_get_contents($path);
		$data = $raw === false ? null : json_decode($raw, true);
		if (!is_array($data) || !isset($data['entries']) || !is_array($data['entries'])) {
			throw new RuntimeException('The glossary file is missing or malformed');
		}
		return new self($data['entries']);
	}

	/** Lower case, accents removed, anything that is not a letter or digit becomes a single space: the folding of glossary keys and expansions, which splits dotted numbers the search configuration keeps whole. */
	public static function fold(string $text): string {
		$text = strtr(mb_strtolower($text, 'UTF-8'), self::FOLD);
		$text = preg_replace('/[^a-z0-9]+/', ' ', $text) ?? '';
		return trim($text);
	}

	/**
	 * The query with the negated spans taken out and the quoted phrases kept: a `-` that starts a word or a quoted
	 * phrase, or a lone `-` before one, negates that span, so its words are left out; a hyphen inside a word (`CIE-10`)
	 * stays part of it, and a `-` inside quotes is literal text. Feeding this text to the search configuration gives the
	 * lexemes the index stores for the positive terms, with dotted numbers kept whole.
	 */
	public static function positiveText(string $query): string {
		$spans = [];
		$masked = preg_replace_callback('/"[^"]*"?/', static function (array $m) use (&$spans): string {
			$spans[] = $m[0];
			return "\x01" . (count($spans) - 1) . "\x01";
		}, $query) ?? '';
		$masked = preg_replace('/(?<!\S)-(?:[^\s"]+|\s+[^\s"]+)/', ' ', $masked) ?? '';
		return trim(preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m): string => $spans[(int)$m[1]] ?? '', $masked) ?? '');
	}

	/** @return list<string> the folded positive words of the query (the spans a `-` negates are left out) */
	public static function positiveWords(string $query): array {
		return array_values(array_filter(explode(' ', self::fold(self::positiveText($query))), static fn (string $t): bool => $t !== ''));
	}

	/** @return list<string> at most MAX_ALTERNATIVES folded phrases, in query order */
	public function alternatives(string $query): array {
		return array_column($this->pairs($query), 1);
	}

	/** @return list<array{0: string, 1: string}> at most MAX_ALTERNATIVES [folded query words, phrase that stands for them], in query order */
	public function pairs(string $query): array {
		$folded = self::fold($query);
		if ($folded === '') {
			return [];
		}
		$tokens = explode(' ', $folded);
		$out = [];
		$seen = [];
		foreach ($tokens as $i => $t) {
			foreach ([$this->byKey, $this->byExpansion] as $index) {
				foreach ($index[$t] ?? [] as [$seq, $add]) {
					if (array_slice($tokens, $i, count($seq)) === $seq && $add !== $folded && !isset($seen[$add])) {
						$seen[$add] = true;
						$out[] = [implode(' ', $seq), $add];
					}
				}
			}
			if (count($out) >= self::MAX_ALTERNATIVES) {
				break;
			}
		}
		return array_slice($out, 0, self::MAX_ALTERNATIVES);
	}
}
