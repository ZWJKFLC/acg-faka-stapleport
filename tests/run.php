<?php
declare(strict_types=1);

use App\Model\Order;
use App\Model\OrderOption;
use App\Model\Pay;
use App\Pay\Stapleport\Impl\Gateway;
use App\Pay\Stapleport\Impl\Remote;
use App\Pay\Stapleport\Impl\Scanner;
use App\Util\PayFactory;
use Illuminate\Database\Capsule\Manager as DB;
use Kernel\Consts\Base;
use Kernel\Exception\JSONException;
use Kernel\Util\Context;

if (PHP_SAPI !== 'cli' || empty($argv[1])) exit(1);
define('BASE_PATH', __DIR__ . '/.lab-' . bin2hex(random_bytes(8)));
define('APP_VERSION', '3.8.8');
mkdir(BASE_PATH, 0700);
register_shutdown_function(static function () {
    $items = new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($items, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir(BASE_PATH);
});
mkdir(BASE_PATH . '/runtime/view/compile', 0700, true);
mkdir(BASE_PATH . '/runtime/view/cache', 0700, true);
$path = '/app/Pay/Stapleport';
mkdir(BASE_PATH . $path, 0700, true);
$items = new RecursiveDirectoryIterator(dirname(__DIR__) . $path, FilesystemIterator::SKIP_DOTS);
foreach (new RecursiveIteratorIterator($items, RecursiveIteratorIterator::SELF_FIRST) as $item) {
    $dest = BASE_PATH . substr($item->getPathname(), strlen(dirname(__DIR__)));
    $item->isDir() ? mkdir($dest, 0700) : copy($item->getPathname(), $dest);
}
$loader = require $argv[1] . '/vendor/autoload.php';
$loader->addPsr4('App\\Pay\\Stapleport\\', BASE_PATH . $path, true);
require __DIR__ . '/transport.php';

function hook(...$args): void {}
function check(bool $truth, string $name): void
{
    if (!$truth) throw new RuntimeException($name);
    ++$GLOBALS['passed'];
}

final class LocalFirewall
{
    public static function inst(): self { return new self(); }
    public function xssKiller(string $input): string { return $input; }
}
final class LocalSchema
{
    public static function ensureOrderSharedError(): void {}
}
class_alias(LocalFirewall::class, 'Kernel\Waf\Firewall');
class_alias(LocalSchema::class, 'App\Util\Schema');

$passed = 0;
$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();
$db->bootEloquent();
$pdo = new class('sqlite::memory:') extends PDO {
    public function exec(string $sql): int|false
    {
        return str_starts_with($sql, 'set session') ? 0 : parent::exec($sql);
    }
};
DB::connection()->setPdo($pdo);
$pdo->exec('CREATE TABLE pay (id INTEGER PRIMARY KEY, handle TEXT, code TEXT, pay_config_id INT);
    CREATE TABLE pay_config (id INTEGER PRIMARY KEY, handle TEXT, name TEXT, config TEXT, sort INT);
    CREATE TABLE "order" (id INTEGER PRIMARY KEY, trade_no TEXT UNIQUE, gateway_amount TEXT, pay_id INT, owner INT, status INT, create_time TEXT);
    CREATE TABLE order_option (id INTEGER PRIMARY KEY, order_id INT, option TEXT)');
foreach ([1 => 'usdsp', 2 => 'usdt'] as $id => $code) {
    $config = json_encode(['network' => $id === 1 ? '' : 'bsc', 'treasury' => '0x' . str_repeat('1', 40)]);
    DB::table('pay_config')->insert(['handle' => 'Stapleport', 'name' => $code, 'config' => $config, 'sort' => 0]);
    DB::table('pay')->insert(['handle' => 'Stapleport', 'code' => $code, 'pay_config_id' => $id]);
}
\App\Util\Context::set('_DB_CONFIG_callback_ip_whitelist', '0');
$orders = new class extends \App\Service\Bind\Order {
    public int $delivered = 0;
    public function orderSuccess(Order $order): string
    {
        $order->status = 1;
        $order->save();
        ++$this->delivered;
        return 'ok';
    }
};
$controller = new \App\Controller\User\Api\Order();
(new ReflectionProperty($controller, 'order'))->setValue($controller, $orders);
$plugins = (new \App\Service\Bind\Pay())->getPlugins();
check(in_array('Stapleport', array_column($plugins, 'handle'), true), 'discovery');
check(str_starts_with((new ReflectionClass(Gateway::class))->getFileName(), BASE_PATH), 'isolated plugin');
const ORIGIN = 'https://shop.example.org';
function callback(string $trade, array $extra = []): bool
{
    global $controller;
    $_GET = ['_PARAMETER' => [$trade]];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Context::set(Base::ROUTE, Gateway::CALLBACK . $trade);
    $request = new class($extra + ['trade' => $trade]) extends Kernel\Context\Request {
        public function __construct(array $fields) { $this->_unsafe_post = $fields; }
    };
    try {
        return $controller->callback($request) === 'success';
    } catch (JSONException) {
        return false;
    }
}
function view(string $trade, bool $status = true): string
{
    $_GET = ['_PARAMETER' => [$trade, 1]];
    if ($status) $_GET['collect_status'] = '1';
    return (new \App\Controller\User\Pay())->order();
}
function state(string $trade): string
{
    return json_decode(view($trade), true, 8, JSON_THROW_ON_ERROR)['state'];
}
$full = '1000000000000000000';
foreach ([1, 2] as $id) {
    Remote::$test = $id === 1;
    Remote::$received = Remote::$live = '0';
    $trade = '20261219000000000' . $id;
    $driver = PayFactory::make(Pay::find($id), $trade, 6.66, ORIGIN . Gateway::CALLBACK . $trade,
        ORIGIN . '/user/index/query?tradeNo=' . $trade, '192.0.2.10');
    foreach (['callbackUrl' => ORIGIN . '/user/api/recharge/callback.' . $trade,
        'amount' => 6.665, 'code' => $id === 1 ? 'usdt' : 'usdsp', 'config' => ['network' => 'invalid']] as $key => $value) {
        $bad = clone $driver;
        $bad->$key = $value;
        try {
            $bad->trade();
            throw new RuntimeException('accepted invalid ' . $key);
        } catch (JSONException) {
            check(true, 'invalid ' . $key);
        }
    }
    $entity = $driver->trade();
    check($entity->getUrl() === '/user/pay/order.' . $trade . '.1', 'cashier');
    DB::table('order')->insert(['trade_no' => $trade, 'gateway_amount' => '6.66', 'pay_id' => $id,
        'owner' => 0, 'status' => 0, 'create_time' => date('Y-m-d H:i:s')]);
    OrderOption::create($id, $entity->getOption());
    check(str_contains(view($trade, false), 'Stapleport'), 'HTML template');
    check(state($trade) === 'pending', 'pending');
    check(!callback($trade), 'unpaid');
    Remote::$mutate = static fn() => DB::table('order')->where('id', $id)->update(['gateway_amount'=>'7.77']);
    check(state($trade) === 'unavailable', 'amount changed while checking');
    Remote::$mutate = null;
    DB::table('order')->where('id', $id)->update(['gateway_amount'=>'6.66', 'pay_id'=>3-$id]);
    check(state($trade) === 'unavailable', 'changed channel');
    DB::table('order')->where('id', $id)->update(['pay_id'=>$id]);
    $rotated = ['network' => $id === 1 ? 'bsc' : 'sp-testnet', 'treasury' => '0x' . str_repeat('5', 40)];
    DB::table('pay_config')->where('id', $id)->update(['config'=>json_encode($rotated)]);
    \App\Util\PayProfile::flush('Stapleport', $id);
    check(state($trade) === 'unavailable', 'rotated config hides address');
    Remote::$failApi = $id === 1;
    Remote::$failRpc = $id === 2;
    Remote::$live = Remote::$received = '1';
    check(state($trade) === 'unavailable', 'partial response failure');
    Remote::$failApi = Remote::$failRpc = false;
    Remote::$live = Remote::$received = '0';
    $page = json_decode(view($trade), true, 8, JSON_THROW_ON_ERROR);
    check($page['state'] === 'confirming' && $page['invoice']['address'] === null, 'partial survives zero');
    Remote::$live = Remote::$received = $full;
    if (Remote::$test) {
        check(state($trade) === 'test_paid', 'test payment');
        check(!callback($trade) && $orders->delivered === 0 && Order::find($id)->status === 0, 'test rejected');
        check(Scanner::run(ORIGIN)['checked'] === 0 && !Remote::$callbacks, 'scanner skips test');
        continue;
    }
    check(state($trade) === 'ready', 'ready');
    check(!callback($trade, ['trade' => '202612190000000001']), 'trade mismatch');
    check(!callback($trade, ['cny' => '6.66', 'state' => 'paid']), 'forged result');
    foreach (['chain_id' => 1, 'channel' => 'invalid', 'wallet_address' => '0x' . str_repeat('a', 40),
        'expires_at' => ['ms' => 1], 'token' => ['address' => 'invalid'], 'expect_amount' => '1'] as $field => $value) {
        Remote::$change = [$field => $value];
        check(!callback($trade), 'reject ' . $field);
    }
    Remote::$change = [];
    foreach (['999999999999999999', '1000000000000000001'] as $amount) {
        Remote::$received = $amount;
        check(!callback($trade), 'chain amount');
    }
    Remote::$received = $full;
    Remote::$stale = true;
    check(!callback($trade), 'stale RPC');
    Remote::$stale = false;
    DB::table('order')->where('id', $id)->update(['gateway_amount' => '6.67']);
    check(!callback($trade), 'CNY mismatch');
    DB::table('order')->where('id', $id)->update(['gateway_amount' => '6.66']);
    check($orders->delivered === 0 && Order::find($id)->status === 0, 'never accepted mismatch');
    check(Scanner::run(ORIGIN) === ['checked' => 1, 'paid' => 1, 'errors' => 0], 'background scanner');
    check(Remote::$callbacks === [[ORIGIN . Gateway::CALLBACK . $trade, 'trade=' . $trade]], 'same host only');
    check(callback($trade) && $orders->delivered === 1, 'verified payment');
    check(state($trade) === 'paid' && !callback($trade) && $orders->delivered === 1, 'duplicate');
    check(Scanner::run(ORIGIN)['checked'] === 0, 'scanner skips paid');
}
echo $passed . " checks passed\n";
