<?php
declare(strict_types=1);

use KramKit\PdfStudio\Controller\Adminhtml\Jobs\Index as JobsIndex;
use KramKit\PdfStudio\Controller\Adminhtml\Printout\View;
use KramKit\PdfStudio\Controller\Adminhtml\Studio\Save;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Queue\Access;
use Magento\Authorization\Model\Acl\Loader\Role;
use Magento\Authorization\Model\Acl\Loader\Rule;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Backend\Model\Auth\Session;
use Magento\Backend\Model\Authorization\RoleLocator;
use Magento\Framework\Acl\AclResource\Provider;
use Magento\Framework\Acl\Builder;
use Magento\Framework\Acl\Data\CacheInterface;
use Magento\Framework\Acl\Loader\ResourceLoader;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\HttpFactory;
use Magento\Framework\App\State;
use Magento\Framework\Authorization;
use Magento\Framework\Authorization\Policy\Acl;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\User\Model\User;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the role fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));

// Keep transaction-local roles and grants out of Magento's shared ACL cache.
$cache = new class implements CacheInterface {
    public function test($identifier): bool
    {
        return false;
    }

    public function load($identifier): bool
    {
        return false;
    }

    public function save($data, $identifier, array $tags = [], $lifeTime = null): bool
    {
        return true;
    }

    public function remove($identifier): bool
    {
        return true;
    }

    public function clean($mode = 'all', array $tags = []): bool
    {
        return true;
    }

    public function getBackend(): never
    {
        throw new LogicException('The fixture does not use a cache backend.');
    }

    public function getLowLevelFrontend(): never
    {
        throw new LogicException('The fixture does not use a cache frontend.');
    }
};
$cacheArgs = ['aclDataCache' => $cache];
$builder = $om->create(Builder::class, [
    'roleLoader' => $om->create(Role::class, $cacheArgs), 'ruleLoader' => $om->create(Rule::class, $cacheArgs),
    'resourceLoader' => $om->create(ResourceLoader::class, ['resourceProvider' => $om->create(Provider::class, $cacheArgs)])
]);
$session = new class extends Session {
    public ?User $user = null;

    public function __construct()
    {
    }

    public function hasUser(): bool
    {
        return $this->user !== null;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }
};
$authorization = new Authorization(new Acl($builder), new RoleLocator($session));
$auth = $om->create(Auth::class, ['authStorage' => $session]);
$context = $om->create(Context::class, compact('authorization', 'auth'));
$save = $om->create(Save::class, ['context' => $context]);
$access = $om->create(Access::class, compact('authorization', 'builder', 'session'));
$studioAllowed = new ReflectionMethod($save, '_isAllowed');

$passed = [];
$check = static function (bool $valid, string $name) use (&$passed): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $name);
    }
    $passed[] = $name;
};
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = static fn(string $name): string => $resource->getTableName($name);
$insert = static function (string $name, array $row) use ($db, $table): int {
    $db->insert($table($name), $row);
    return (int)$db->lastInsertId($table($name));
};
$suffix = bin2hex(random_bytes(5));
$prefix = 'KramKit_PdfStudio::';
$grants = [
    'editor' => [$prefix . 'edit'],
    'publisher' => [$prefix . 'edit', $prefix . 'publish'],
    'operator' => [$prefix . 'jobs', $prefix . 'print', 'Magento_Sales::actions_view', 'Magento_Sales::sales_invoice'],
    'settings' => [$prefix . 'settings']
];
$db->beginTransaction();
try {
    $roles = $owners = [];
    foreach ($grants as $name => $permissions) {
        $username = 'pdf_role_' . $name . '_' . $suffix;
        $roles[$name] = $insert('authorization_role', ['role_type' => 'G', 'tree_level' => 1, 'role_name' => $username]);
        $owners[$name] = $insert('admin_user', ['username' => $username, 'password' => '!', 'is_active' => 1]);
        $insert('authorization_role', [
            'parent_id' => $roles[$name], 'role_type' => 'U', 'tree_level' => 2, 'role_name' => $username,
            'user_id' => $owners[$name], 'user_type' => UserContextInterface::USER_TYPE_ADMIN
        ]);
        foreach ($permissions as $permission) {
            $insert('authorization_rule', ['role_id' => $roles[$name], 'resource_id' => $permission, 'permission' => 'allow']);
        }
    }

    $actAs = static function (string $name) use ($om, $owners, $session, $builder): void {
        $session->user = $om->create(User::class)->load($owners[$name]);
        $builder->resetRuntimeAcl();
    };
    $profile = $om->get(Schema::class)->defaults('order');
    $profile['name'] = 'Permission fixture ' . $suffix;
    $submit = static function (string $mode, int $id, int $revision) use ($om, $save, $profile): array {
        $om->get(RequestInterface::class)->setPostValue([
            'mode' => $mode, 'id' => (string)$id, 'revision' => (string)$revision,
            'config' => json_encode($profile, JSON_THROW_ON_ERROR)
        ]);
        $response = $om->get(HttpFactory::class)->create();
        $save->execute()->renderResult($response);
        return [$response->getHttpResponseCode(), json_decode($response->getBody(), true, 32, JSON_THROW_ON_ERROR)];
    };
    $actAs('editor');
    $check($studioAllowed->invoke($save), 'restricted editor can reach profile saving');
    [$status, $body] = $submit('draft', 0, 0);
    $profileId = (int)($body['profile']['id'] ?? 0);
    $check($status === 200 && $profileId > 0 && (int)$body['profile']['published'] === 0,
        'restricted editor persists an unpublished draft');
    [$status, $body] = $submit('publish', $profileId, 1);
    $check($status === 422 && isset($body['error']), 'restricted editor cannot publish the draft');
    $check(!$authorization->isAllowed(View::ADMIN_RESOURCE) && !$authorization->isAllowed($prefix . 'settings'),
        'restricted editor lacks print and settings permissions');

    $actAs('publisher');
    $check($studioAllowed->invoke($save), 'publisher can reach profile saving');
    [$status, $body] = $submit('publish', $profileId, 1);
    $check($status === 200 && (int)($body['profile']['published'] ?? 0) === 2, 'publisher publishes the saved draft');
    [$status, $body] = $submit('disable', $profileId, 2);
    $check($status === 200 && (int)($body['profile']['published'] ?? -1) === 0, 'publisher withdraws the published revision');
    $check(!$authorization->isAllowed(JobsIndex::ADMIN_RESOURCE), 'publisher cannot manage print jobs');

    $actAs('operator');
    $check($authorization->isAllowed(View::ADMIN_RESOURCE) && $access->owner() === $owners['operator']
        && $access->permits('order', 'pdf') && !$access->audit(), 'print operator can generate and queue personal order prints');
    $check(!$studioAllowed->invoke($save) && !$access->permits('invoice', 'facturx') && !$access->permits('shipment', 'pdf'),
        'print operator cannot edit or bypass electronic and native document permissions');

    $actAs('settings');
    $check($authorization->isAllowed($prefix . 'settings') && !$studioAllowed->invoke($save)
        && !$authorization->isAllowed(View::ADMIN_RESOURCE), 'settings administrator can configure PDF Studio without editing or printing');
    $denied = false;
    try {
        $access->owner();
    } catch (AuthorizationException) {
        $denied = true;
    }
    $check($denied, 'settings administrator cannot access print jobs');

    $session->user = null;
    $state->emulateAreaCode(Area::AREA_CRONTAB, static function () use ($access, $owners, $roles, $db, $table, $prefix, $check): void {
        $check($access->worker($owners['operator'], 'order', 'pdf') && $access->worker($owners['operator'], 'invoice', 'pdf'),
            'worker resolves the active owner role without a backend session');
        $check(!$access->worker($owners['settings'], 'order', 'pdf') && !$access->worker($owners['editor'], 'order', 'pdf')
            && !$access->worker($owners['operator'], 'invoice', 'facturx') && !$access->worker($owners['operator'], 'shipment', 'pdf'),
            'worker denies owners and formats that lack the current grants');
        $db->delete($table('authorization_rule'), ['role_id = ?' => $roles['operator'], 'resource_id = ?' => $prefix . 'print']);
        $check(!$access->worker($owners['operator'], 'order', 'pdf'), 'worker detects revoked print permission');
        $db->insert($table('authorization_rule'), [
            'role_id' => $roles['operator'], 'resource_id' => $prefix . 'print', 'permission' => 'allow'
        ]);
        $db->update($table('admin_user'), ['is_active' => 0], ['user_id = ?' => $owners['operator']]);
        $check(!$access->worker($owners['operator'], 'order', 'pdf'), 'worker denies disabled job owners');
    });
} finally {
    $session->user = null;
    $builder->resetRuntimeAcl();
    $db->rollBack();
}

$check(!$db->fetchOne($db->select()->from($table('authorization_role'), 'role_id')->where('role_id IN (?)', $roles))
    && !$db->fetchOne($db->select()->from($table('admin_user'), 'user_id')->where('user_id IN (?)', $owners))
    && !$db->fetchOne($db->select()->from($table('kramkit_pdf_profile'), 'profile_id')->where('profile_id = ?', $profileId)),
    'synthetic roles, admin records and the profile roll back');
foreach ($passed as $name) {
    echo 'PASS ' . $name . PHP_EOL;
}
