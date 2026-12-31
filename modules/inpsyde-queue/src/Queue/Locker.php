<?php

/*
 * This file is part of the OneStock package.
 *
 * (c) Inpsyde GmbH
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Queue;

/**
 * Interface Locker
 * @package Inpsyde\Queue\Queue
 */
interface Locker
{
    /**
     * Must be atomic, so that only one caller can get the lock.
     *
     * @return bool False if the lock is already taken.
     */
    public function lock(): bool;

    /**
     * Releases the lock only if this instance holds it.
     */
    public function unlock(): bool;
}
