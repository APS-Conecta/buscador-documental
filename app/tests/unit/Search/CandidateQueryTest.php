<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\unit\Search;

use OCA\BuscadorDocumental\Db\IndexDb;
use OCA\BuscadorDocumental\Search\CandidateQuery;
use OCA\BuscadorDocumental\Search\Filters;
use PHPUnit\Framework\TestCase;

/**
 * How many statements a keyword search sends that read the planner's word statistics (pg_stats): the strict pass and the
 * OR relaxation must share one answer, so a relaxed search costs one such statement, not two.
 */
class CandidateQueryTest extends TestCase {
	/** @var list<string> the SQL of every rows() statement that read pg_stats */
	private array $stats = [];
	/** @var list<string> the words the statistics table reports as common */
	private array $common = [];
	/** @var list<string> the lexemes the search configuration reads back for the query's positive text */
	private array $lexemes = ['hemoglobina', 'glicosilada'];
	/** @var list<string> the tsquery parameter of every keyword statement the search sends */
	private array $tsquery = [];

	/** An IndexDb that counts the pg_stats statements and scripts the rest of the keyword search: no Postgres runs. */
	private function db(): IndexDb {
		$db = $this->createMock(IndexDb::class);
		$db->method('rows')->willReturnCallback(function (string $sql, array $params = []): array {
			if (str_contains($sql, 'pg_stats')) {
				$this->stats[] = $sql;
				return array_map(static fn (string $t): array => ['term' => $t], $this->common);
			}
			if (str_contains($sql, 'unnest(to_tsvector')) {
				return array_map(static fn (string $t): array => ['lexeme' => $t], $this->lexemes);
			}
			if (str_contains($sql, 'WITH cand AS MATERIALIZED')) {
				$this->tsquery[] = (string) $params[0];     // the statement's first bound value, its tsquery parameter
				return [];                        // both fts() passes match nothing: the strict pass stays thin
			}
			return [['n' => 5000]];              // accessibleFiles(): a reader of many files, so the word-index plans apply
		});
		return $db;
	}

	/** @dataProvider relaxModes */
	public function testARelaxedSearchReadsTheWordStatisticsOnce(bool $relax, string $note): void {
		$this->common = ['hemoglobina'];
		(new CandidateQuery($this->db()))->exacta('hemoglobina glicosilada', [], "u:u", new Filters(), 50, $relax);
		$this->assertCount(1, $this->stats, $note);
	}

	/** @return list<array{0: bool, 1: string}> */
	public static function relaxModes(): array {
		return [
			[true, 'the relaxation is the only leg'],
			[false, 'the strict leg is the only one'],
		];
	}

	public function testAStrictPassWithNoMatchesRelaxesWithTheStatisticsItAlreadyRead(): void {
		(new CandidateQuery($this->db()))->exacta('hemoglobina glicosilada', [], "u:u", new Filters(), 50, null);
		$this->assertCount(1, $this->stats);
	}

	public function testAQueryWithNoWordsReadsNoWordStatistics(): void {
		$this->lexemes = [];                    // the search configuration reads no lexeme from the query's text
		(new CandidateQuery($this->db()))->exacta('***', [], "u:u", new Filters(), 50, true);
		$this->assertSame([], $this->stats);
	}

	public function testTheRelaxedOrJoinsEachLexemeAsAQuotedTsqueryTerm(): void {
		$this->lexemes = ['ley', 'x.com:8080/p', "d'artagnan"];
		(new CandidateQuery($this->db()))->exacta('ley https://x.com:8080/p', [], "u:u", new Filters(), 50, true);
		$this->assertSame(["'ley' | 'x.com:8080/p' | 'd''artagnan'"], $this->tsquery, 'a quoted term keeps the parser\'s own syntax inside the lexeme, an embedded quote doubled');
	}
}
