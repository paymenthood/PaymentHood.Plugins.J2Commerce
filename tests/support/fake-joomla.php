<?php
// Stand-ins for the parts of Joomla and J2Commerce that the plugin's webhook and the buyer's pages touch, for the
// plain-PHP checks in tests/webhook-order-check.php: the application (its input, session, site secret and end), the
// order table, the order history, the stored connection (the plugin's row of #__extensions), the HTTP client, the log
// and php://input. No Joomla, no J2Commerce, no database and no network.
//
// They do what the real ones do only as far as the plugin uses them. What Joomla and J2Commerce do around the plugin
// (com_ajax, checkout.confirmPayment, the session) is not checked by them.
//
// Each request runs in a PHP process of its own (World::run), and ends as in Joomla: by returning, by close() or a
// redirect, or by the plugin's own exit. What it did is printed at the end, as JSON (World::dump).

namespace PaymenthoodChecks {

    // For the command-line checks alone: these classes carry Joomla's names and must never meet the real ones.
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    /** One request: what it is made of, and what the plugin did with it. */
    final class World
    {
        public const BASE = 'https://shop.example/';

        public static array $query = [];
        public static string $sessionId = '';
        public static string $siteSecret = '';
        public static string $customData = '';
        public static array $allHeaders = [];

        /** @var array<int, array{0: string, 1: string, 2: int, 3: string}> method, a part of the address, code, body */
        public static array $httpAnswers = [];

        /** @var array<string, array<string, mixed>> The orders by their order_id, as they are at the end. */
        public static array $orders = [];

        public static array $orderLoads = [];
        public static array $orderWrites = [];
        public static array $history = [];
        public static array $httpCalls = [];
        public static array $dbWrites = [];
        public static array $logs = [];
        public static array $errorLogs = [];
        public static array $layouts = [];
        public static array $phpErrors = [];
        public static ?string $ended = null;
        public static ?string $redirect = null;
        public static $result = null;

        public static ?FakeApplication $app = null;
        public static ?FakeSession $session = null;
        public static ?FakeDatabase $db = null;

        /** Runs one request to the plugin and ends the process; dump() prints what it did. */
        public static function run(array $case): void
        {
            self::$query       = $case['query'];
            self::$sessionId   = $case['session'];
            self::$siteSecret  = $case['siteSecret'];
            self::$customData  = json_encode(['connection' => $case['connection']]);
            self::$orders      = $case['orders'];
            self::$allHeaders  = $case['allHeaders'];
            self::$httpAnswers = $case['http'];
            self::$app         = new FakeApplication();
            self::$session     = new FakeSession();
            self::$db          = new FakeDatabase();

            foreach ($case['server'] as $name => $value) {
                $_SERVER[$name] = $value;
            }

            PhpInputStream::$body = $case['body'];
            stream_wrapper_unregister('php');
            stream_wrapper_register('php', PhpInputStream::class);

            // A warning, a notice or a deprecation is noted, and fails the check that made it.
            set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
                World::$phpErrors[] = $message . ' (' . basename($file) . ':' . $line . ')';

                return true;
            });

            // Nothing is printed before the end: the plugin sets the response code, which PHP refuses once output has
            // started.
            ob_start();
            register_shutdown_function([self::class, 'dump']);

            $plugin = new \J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Extension\Paymenthood(
                new FakeDispatcher(),
                ['type' => 'j2commerce', 'name' => 'payment_paymenthood', 'params' => json_encode($case['params'])],
                new \Joomla\CMS\Language\Language(),
                self::$db
            );

            $event = new \Joomla\Event\Event($case['eventName'], $case['arguments']);
            $plugin->{$case['method']}($event);

            self::$result = $event->getArgument('result');
            self::$ended  = 'returned';

            exit(0);
        }

        public static function dump(): void
        {
            $output = '';

            while (ob_get_level() > 0) {
                $output = (string) ob_get_clean() . $output;
            }

            echo json_encode([
                'ended'       => self::$ended ?? 'exit',
                'status'      => (int) http_response_code(),
                'output'      => $output,
                'redirect'    => self::$redirect,
                'result'      => self::$result,
                'logs'        => self::$logs,
                'errorLogs'   => self::$errorLogs,
                'httpCalls'   => self::$httpCalls,
                'orderLoads'  => self::$orderLoads,
                'orderWrites' => self::$orderWrites,
                'orders'      => self::$orders,
                'history'     => self::$history,
                'layouts'     => self::$layouts,
                'dbWrites'    => self::$dbWrites,
                'phpErrors'   => self::$phpErrors,
                'fatal'       => error_get_last()['message'] ?? null,
            ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
    }

    final class FakeDispatcher implements \Joomla\Event\DispatcherInterface
    {
    }

    final class FakeApplication
    {
        public function getInput(): FakeInput
        {
            return new FakeInput(World::$query);
        }

        public function getSession(): FakeSession
        {
            return World::$session;
        }

        public function getIdentity()
        {
            return null;
        }

        public function isClient($identifier): bool
        {
            return $identifier === 'site';
        }

        /** The site's configuration: of it, the plugin reads the secret alone. */
        public function get($name, $default = null)
        {
            return $name === 'secret' ? World::$siteSecret : $default;
        }

        public function setHeader(...$arguments): void
        {
        }

        public function enqueueMessage($message, $type = 'message'): void
        {
        }

        public function bootComponent($component): FakeComponent
        {
            return new FakeComponent();
        }

        public function redirect($url, $status = 303): void
        {
            World::$redirect = $url;
            World::$ended    = 'redirect';

            exit;
        }

        public function close($code = 0): void
        {
            World::$ended = 'close';

            exit($code);
        }
    }

    /** The request's query, filtered as Joomla's input filters it, as far as the plugin asks. */
    final class FakeInput
    {
        public function __construct(private array $data)
        {
        }

        public function get($name, $default = null, $filter = 'cmd')
        {
            if (!array_key_exists($name, $this->data)) {
                return $default;
            }

            return self::clean($this->data[$name], strtoupper((string) $filter));
        }

        public function getCmd($name, $default = '')
        {
            return $this->get($name, $default, 'cmd');
        }

        public function getString($name, $default = '')
        {
            return $this->get($name, $default, 'string');
        }

        public function getInt($name, $default = 0)
        {
            return $this->get($name, $default, 'int');
        }

        public function getMethod(): string
        {
            return 'GET';
        }

        /** A value in parts (name[]=...) comes back in parts, as from Joomla's filter. */
        private static function clean($value, string $filter)
        {
            if (is_array($value)) {
                return array_map(static function ($item) use ($filter) {
                    return self::clean($item, $filter);
                }, $value);
            }

            switch ($filter) {
                case 'RAW':
                    return $value;
                case 'INT':
                    return (int) $value;
                case 'CMD':
                    return ltrim((string) preg_replace('/[^A-Z0-9_\.-]/i', '', (string) $value), '.');
                default:
                    return strip_tags((string) $value);
            }
        }
    }

    final class FakeSession
    {
        private array $data = [];

        public function getId(): string
        {
            return World::$sessionId;
        }

        public function get($name, $default = null)
        {
            return $this->data[$name] ?? $default;
        }

        public function set($name, $value = null)
        {
            $this->data[$name] = $value;
        }

        public function remove($name)
        {
            unset($this->data[$name]);
        }
    }

    final class FakeComponent
    {
        public function getMVCFactory(): FakeMvcFactory
        {
            return new FakeMvcFactory();
        }
    }

    final class FakeMvcFactory
    {
        public function createTable($name, $prefix = '', $config = [])
        {
            return $name === 'Order' ? new FakeOrderTable() : null;
        }
    }

    /** J2Commerce's order table: an order by its order_id from World::$orders, and every store() noted. */
    #[\AllowDynamicProperties]
    final class FakeOrderTable
    {
        public function load($keys = null, $reset = true)
        {
            $orderId              = (string) (is_array($keys) ? ($keys['order_id'] ?? '') : $keys);
            World::$orderLoads[] = $orderId;

            if (!isset(World::$orders[$orderId])) {
                return false;
            }

            foreach (World::$orders[$orderId] as $field => $value) {
                $this->$field = $value;
            }

            return true;
        }

        public function store($updateNulls = false)
        {
            $orderId              = (string) $this->order_id;
            World::$orderWrites[] = ['order_id' => $orderId, 'order_state_id' => (int) $this->order_state_id];

            foreach (get_object_vars($this) as $field => $value) {
                World::$orders[$orderId][$field] = $value;
            }

            return true;
        }

        public function getError()
        {
            return '';
        }
    }

    /** A plugin's settings: the params it was made with, as a JSON text or an array. */
    final class FakeParams
    {
        private array $data;

        public function __construct($params)
        {
            $data       = is_string($params) ? json_decode($params, true) : $params;
            $this->data = is_array($data) ? $data : [];
        }

        public function get($name, $default = null)
        {
            return array_key_exists($name, $this->data) ? $this->data[$name] : $default;
        }
    }

    final class FakeQuery
    {
        public string $type = '';
        public array $columns = [];
        public string $table = '';
        public array $sets = [];
        public array $wheres = [];

        public function select($columns): self
        {
            $this->type    = 'select';
            $this->columns = array_merge($this->columns, (array) $columns);

            return $this;
        }

        public function from($table): self
        {
            $this->table = $table;

            return $this;
        }

        public function update($table): self
        {
            $this->type  = 'update';
            $this->table = $table;

            return $this;
        }

        public function set($set): self
        {
            $this->sets[] = $set;

            return $this;
        }

        public function where($where): self
        {
            $this->wheres[] = $where;

            return $this;
        }
    }

    /** One row: the plugin's own of #__extensions, whose custom_data holds the connection. Writes are noted. */
    final class FakeDatabase implements \Joomla\Database\DatabaseInterface
    {
        private ?FakeQuery $query = null;

        public function getQuery($new = false): FakeQuery
        {
            return new FakeQuery();
        }

        public function quoteName($name)
        {
            return is_array($name) ? array_map([$this, 'quoteName'], $name) : '`' . $name . '`';
        }

        public function quote($text): string
        {
            return "'" . str_replace("'", "''", (string) $text) . "'";
        }

        public function setQuery($query): self
        {
            $this->query = $query;

            return $this;
        }

        public function loadObject()
        {
            if ($this->query === null || $this->query->type !== 'select' || $this->query->table !== '`#__extensions`') {
                return null;
            }

            $row = ['custom_data' => World::$customData, 'params' => '{}', 'extension_id' => 42];

            return (object) array_intersect_key($row, array_flip(array_map(static function ($column) {
                return trim((string) $column, '`');
            }, $this->query->columns)));
        }

        public function loadResult()
        {
            $row = (array) $this->loadObject();

            return $row === [] ? null : reset($row);
        }

        public function execute(): bool
        {
            if ($this->query !== null && $this->query->type === 'update') {
                World::$dbWrites[] = implode(', ', $this->query->sets);
            }

            return true;
        }
    }

    /** Every call is noted; the first of World::$httpAnswers that fits answers it, and none: there is no network. */
    final class FakeHttp
    {
        public function get($url, $headers = [], $timeout = null)
        {
            return $this->call('GET', $url, null, $headers);
        }

        public function post($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('POST', $url, $data, $headers);
        }

        public function patch($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('PATCH', $url, $data, $headers);
        }

        private function call(string $method, string $url, $body, array $headers)
        {
            World::$httpCalls[] = ['method' => $method, 'url' => $url, 'body' => $body];

            foreach (World::$httpAnswers as [$answerMethod, $part, $code, $answer]) {
                if ($answerMethod === $method && str_contains($url, $part)) {
                    return (object) ['code' => $code, 'body' => $answer, 'headers' => []];
                }
            }

            throw new \RuntimeException('There is no network in the checks.');
        }
    }

    /** php://input: the body the check sends. Only php://input is stood in for. */
    final class PhpInputStream
    {
        public static string $body = '';

        /** @var resource|null */
        public $context;

        private int $position = 0;

        public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
        {
            $this->position = 0;

            return $path === 'php://input';
        }

        public function stream_read(int $count): string
        {
            $chunk           = (string) substr(self::$body, $this->position, $count);
            $this->position += strlen($chunk);

            return $chunk;
        }

        public function stream_eof(): bool
        {
            return $this->position >= strlen(self::$body);
        }

        public function stream_stat(): array
        {
            return ['size' => strlen(self::$body)];
        }
    }
}

namespace {

    use PaymenthoodChecks\World;

    // PHP has it only behind a web server.
    if (!function_exists('getallheaders')) {
        function getallheaders()
        {
            return World::$allHeaders;
        }
    }
}

namespace Joomla\CMS {

    use PaymenthoodChecks\World;

    class Factory
    {
        public static function getApplication()
        {
            return World::$app;
        }
    }
}

namespace Joomla\CMS\Uri {

    use PaymenthoodChecks\World;

    class Uri
    {
        public static function base($pathonly = false)
        {
            return $pathonly ? '' : World::BASE;
        }

        public static function root($pathonly = false, $path = null)
        {
            return $pathonly ? '' : World::BASE;
        }
    }
}

namespace Joomla\CMS\Language {

    class Language
    {
    }

    /** A text is its key, with what was put into it: a check then tells which text it was. */
    class Text
    {
        public static function _($string, ...$arguments)
        {
            return $string;
        }

        public static function sprintf($string, ...$arguments)
        {
            return $string . '(' . implode(', ', $arguments) . ')';
        }
    }
}

namespace Joomla\CMS\Log {

    use PaymenthoodChecks\World;

    class Log
    {
        public const ALL     = 30719;
        public const ERROR   = 8;
        public const WARNING = 16;
        public const INFO    = 64;

        public static function addLogger(...$arguments): void
        {
        }

        public static function add($entry, $priority = self::INFO, $category = '', $date = null, array $context = []): void
        {
            World::$logs[] = (string) $entry;

            if ($priority === self::ERROR) {
                World::$errorLogs[] = (string) $entry;
            }
        }
    }
}

namespace Joomla\CMS\Http {

    class HttpFactory
    {
        public static function getHttp(...$arguments)
        {
            return new \PaymenthoodChecks\FakeHttp();
        }
    }
}

namespace Joomla\CMS\Plugin {

    class CMSPlugin
    {
        public $params;

        public function __construct($dispatcher = null, array $config = [])
        {
            $this->params = new \PaymenthoodChecks\FakeParams($config['params'] ?? []);
        }
    }
}

namespace Joomla\Database {

    interface DatabaseInterface
    {
    }

    trait DatabaseAwareTrait
    {
        private $databaseAwareTraitDatabase;

        protected function getDatabase(): DatabaseInterface
        {
            return $this->databaseAwareTraitDatabase;
        }

        public function setDatabase(DatabaseInterface $db): void
        {
            $this->databaseAwareTraitDatabase = $db;
        }
    }
}

namespace Joomla\Event {

    interface DispatcherInterface
    {
    }

    interface SubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }

    class Event
    {
        private $name;
        private $arguments;

        public function __construct($name, array $arguments = [])
        {
            $this->name      = $name;
            $this->arguments = $arguments;
        }

        public function getArguments()
        {
            return $this->arguments;
        }

        public function getArgument($name, $default = null)
        {
            return $this->arguments[$name] ?? $default;
        }

        public function setArgument($name, $value)
        {
            $this->arguments[$name] = $value;

            return $this;
        }
    }
}

namespace J2Commerce\Component\J2commerce\Administrator\Helper {

    use PaymenthoodChecks\World;

    class OrderHistoryHelper
    {
        public static function add(string $orderId, string $comment = '', int $orderStateId = 0, ...$more): void
        {
            World::$history[] = ['order_id' => $orderId, 'comment' => $comment, 'order_state_id' => $orderStateId];
        }
    }
}

namespace J2Commerce\Component\J2commerce\Administrator\Library\Plugins {

    use PaymenthoodChecks\World;

    trait PluginLayoutTrait
    {
        /** The layout is not drawn: its name and its variables are noted, which the checks read. */
        protected function resolvePluginLayout($layout, $data = [])
        {
            World::$layouts[] = ['layout' => $layout, 'vars' => (array) ($data['vars'] ?? [])];

            return '[layout:' . $layout . ']';
        }
    }
}
