<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

(new Cms\Admin(Cms\Site::load(dirname(__DIR__, 2))))->run();
