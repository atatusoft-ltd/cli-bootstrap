<?php

declare(strict_types=1);

// The entrypoint must be usable before Composer's application autoloader runs.
require_once __DIR__ . '/src/MetadataReader.php';
require_once __DIR__ . '/src/InstalledMetadata.php';
require_once __DIR__ . '/src/PackageGraph.php';
require_once __DIR__ . '/src/AutoloadRules.php';
require_once __DIR__ . '/src/Runtime.php';
require_once __DIR__ . '/src/Bootstrap.php';
