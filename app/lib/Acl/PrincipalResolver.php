<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Acl;

use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * The caller's principal set. `x:recheck` is always in it, and the same marker is stored on files whose access is
 * not modelled, so the prefilter never drops them and the live recheck decides (ADR-0003).
 */
class PrincipalResolver {
	public const RECHECK = 'x:recheck';

	public function __construct(private IUserManager $users, private IGroupManager $groups) {
	}

	/** @return list<string> */
	public function forUser(string $uid): array {
		$p = ['u:' . $uid, self::RECHECK];
		$user = $this->users->get($uid);
		if ($user !== null) {
			foreach ($this->groups->getUserGroupIds($user) as $gid) {
				$p[] = 'g:' . $gid;
			}
		}
		return array_values(array_unique($p));
	}
}
