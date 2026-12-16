<?php

declare(strict_types = 1);

namespace Syde\Vendor\Zettle\OomphInc\ComposerInstallersExtender\Installers;

use Composer\Installers\BaseInstaller;

/**
 * Provides a custom installer class for custom installer types.
 *
 * By default, the parent class has no specified locations. By not providing an
 * array of locations we are forcing the installer to use custom installer
 * paths.
 */
class CustomInstaller extends BaseInstaller
{
}
