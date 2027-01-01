<?php
declare(strict_types=1);

use KramKit\PdfStudio\Console\Command\Check;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Cache\StateInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Tester\CommandTester;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$cache = $om->get(StateInterface::class);
$enabled = $cache->isEnabled('translate');
try {
    // Exercise theme translation lookup on cache misses in this process only.
    $cache->setEnabled('translate', false);
    $command = $om->get(Check::class);
    foreach ($om->get(StoreManagerInterface::class)->getStores() as $store) {
        if (!$store->isActive()) {
            continue;
        }
        $test = new CommandTester($command);
        $status = $test->execute(['--store' => $store->getCode(), '--published' => true, '--readiness' => true]);
        $result = $test->getDisplay();
        echo $result;
        if ($status !== 0 || !str_contains($result, 'PASS Magento encryption round trip')
            || !str_contains($result, 'PASS Nine PDF Studio tables')
            || preg_match_all('/^PASS [a-z]+ \(\d+ pages, /m', $result) < count(\KramKit\PdfStudio\Model\Profile\Schema::TYPES)) {
            throw new RuntimeException('Sample rendering failed with an empty translation cache.');
        }
    }
} finally {
    $cache->setEnabled('translate', $enabled);
}
