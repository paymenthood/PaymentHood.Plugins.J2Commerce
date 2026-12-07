<?php
// Stand-ins for the parts of Joomla and J2Commerce that the plugin's connect, its payment events and the buyer's pages
// touch, for the plain-PHP checks in tests/webhook-order-check.php: the application (its input, session and user state,
// site secret, logged-in administrator, messages and end), Joomla's form token and router, the order table, the order
// history, the stored connection (the plugin's row of #__extensions), the HTTP client, the log and php://input. No Joomla,
// no J2Commerce, no database and no network.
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

        /** The application ('site' or 'administrator'), the request's method, and Joomla's form token check. */
        public static string $client = 'site';
        public static string $method = 'GET';
        public static bool $formTokenValid = false;

        /** The logged-in user (id, and whether every right is granted), or null for a visitor. */
        public static ?array $user = null;

        /** @var array<string, array<string, mixed>> The order information (billing names, phone) by order_id. */
        public static array $orderInfo = [];

        /** Whether an order's store() fails, as a database error makes it, and whether a line of its history does. */
        public static bool $storeFails = false;
        public static bool $historyFails = false;

        /** Whether a transaction is open, and how many lines the history had when it started (a rollback undoes the rest). */
        public static bool $inTransaction = false;
        public static int $historyAtStart = 0;

        /** The history's lines written while no transaction was open. */
        public static int $historyOutside = 0;

        /** How often each of $httpAnswers has answered, by its index. */
        public static array $httpUses = [];

        /** What the HTTP client throws where no answer fits: there is no network. */
        public static string $httpFailure = 'There is no network in the checks.';

        /** configuration.php's live_site ('' for none), and the address a request names (its Host), which a sender chooses. */
        public static string $liveSite = '';
        public static string $requestBase = self::BASE;

        /** The plugin's params as #__extensions holds them (where versions before 1.1.0 kept the connection). */
        public static array $extensionParams = [];

        /** Whether the plugin's row of #__extensions cannot be read, or cannot be written, as a database error makes it. */
        public static bool $extensionFails = false;
        public static bool $extensionWriteFails = false;

        /**
         * @var array<string, array<string, mixed>> What another writer changes on an order (by its order_id) just before
         *                                          this request's lock of the order's row is granted.
         */
        public static array $onLock = [];

        /** The orders whose row was locked (SELECT ... FOR UPDATE), and the transactions: start, commit, rollback. */
        public static array $locks = [];
        public static array $transactions = [];

        /**
         * @var array<int, array{0: string, 1: string, 2: int, 3: string, 4?: int|null, 5?: string|null, 6?: array}> method,
         *     a part of the address, code, body, how many times it answers (always where not given or null), the
         *     Authorization header of the only calls it answers (any where not given or null), and a connection another
         *     request stores while this call is on its way (none where not given)
         */
        public static array $httpAnswers = [];

        /** Joomla's HTTP transports this server has (HttpFactory picks among them). */
        public static array $httpTransports = ['curl', 'socket', 'stream'];

        /** Joomla's user state of the session (getUserState / setUserState), by its full key, as the request left it. */
        public static array $userState = [];

        /** @var array<string, array<string, mixed>> The orders by their order_id, as they are at the end. */
        public static array $orders = [];

        public static array $orderLoads = [];
        public static array $orderWrites = [];
        public static array $history = [];
        public static array $httpCalls = [];
        public static array $dbWrites = [];

        /** How many HTTP calls were made before each write of dbWrites: what was asked before the write. */
        public static array $dbWritesAt = [];
        public static array $logs = [];
        public static array $errorLogs = [];
        public static array $layouts = [];
        public static array $messages = [];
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
            self::$query           = $case['query'];
            self::$sessionId       = $case['session'];
            self::$siteSecret      = $case['siteSecret'];
            self::$customData      = json_encode(['connection' => $case['connection']]);
            self::$orders          = $case['orders'];
            self::$orderInfo       = $case['orderInfo'] ?? [];
            self::$storeFails      = $case['storeFails'] ?? false;
            self::$historyFails    = $case['historyFails'] ?? false;
            self::$allHeaders      = $case['allHeaders'];
            self::$httpAnswers     = $case['http'];
            self::$client          = $case['client'] ?? 'site';
            self::$method          = $case['httpMethod'] ?? 'GET';
            self::$formTokenValid  = $case['formTokenValid'] ?? false;
            self::$user            = $case['user'] ?? null;
            self::$liveSite        = $case['liveSite'] ?? '';
            self::$requestBase     = $case['requestBase'] ?? self::BASE;
            self::$extensionParams = $case['pluginParams'] ?? [];
            self::$extensionFails  = $case['connectionFails'] ?? false;
            self::$extensionWriteFails = $case['connectionWriteFails'] ?? false;
            self::$onLock          = $case['onLock'] ?? [];
            self::$userState       = $case['userState'] ?? [];
            self::$httpTransports  = $case['transports'] ?? ['curl', 'socket', 'stream'];
            self::$app             = new FakeApplication();
            self::$session         = new FakeSession($case['sessionData'] ?? []);
            self::$db              = new FakeDatabase();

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

            // The arguments came as JSON: those J2Commerce hands over as objects (an order) are made objects again.
            $arguments = $case['arguments'];

            foreach ($case['objectArguments'] ?? [] as $index) {
                $arguments[$index] = (object) $arguments[$index];
            }

            $event = new \Joomla\Event\Event($case['eventName'], $arguments);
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
                'historyOutside' => self::$historyOutside,
                'layouts'     => self::$layouts,
                'dbWrites'    => self::$dbWrites,
                'dbWritesAt'  => self::$dbWritesAt,
                'messages'    => self::$messages,
                'sessionData' => self::$session?->all() ?? [],
                'userState'   => self::$userState,
                'locks'       => self::$locks,
                'transactions' => self::$transactions,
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
            return World::$user === null ? null : new FakeUser(World::$user);
        }

        public function isClient($identifier): bool
        {
            return $identifier === World::$client;
        }

        /** The site's configuration: of it, the plugin reads the secret and live_site alone. */
        public function get($name, $default = null)
        {
            return match ($name) {
                'secret'    => World::$siteSecret,
                'live_site' => World::$liveSite,
                default     => $default,
            };
        }

        public function setHeader(...$arguments): void
        {
        }

        public function enqueueMessage($message, $type = 'message'): void
        {
            World::$messages[] = ['message' => (string) $message, 'type' => (string) $type];
        }

        /** The session's user state, where J2Commerce keeps the order of its checkout (j2commerce.order_id). */
        public function getUserState($key, $default = null)
        {
            return World::$userState[$key] ?? $default;
        }

        public function setUserState($key, $value)
        {
            World::$userState[$key] = $value;

            return $value;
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
            return World::$method;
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

    /** A logged-in user: an administrator whom every right asked for is granted, or none where 'rights' is false. */
    final class FakeUser
    {
        public int $id;

        public function __construct(private array $user)
        {
            $this->id = (int) ($user['id'] ?? 0);
        }

        public function authorise($action, $assetName = null): bool
        {
            return (bool) ($this->user['rights'] ?? true);
        }
    }

    final class FakeSession
    {
        public function __construct(private array $data = [])
        {
        }

        public function all(): array
        {
            return $this->data;
        }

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

            if (World::$storeFails) {
                return false;
            }

            foreach (get_object_vars($this) as $field => $value) {
                World::$orders[$orderId][$field] = $value;
            }

            return true;
        }

        public function getError()
        {
            return '';
        }

        /** J2Commerce's order information: the billing names and phones of World::$orderInfo, as an object. */
        public function getOrderInformation()
        {
            return (object) (World::$orderInfo[(string) ($this->order_id ?? '')] ?? []);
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
        /** @var array<int, FakeQuery> The queries written into SQL text (a lock's), by the number their text names. */
        public static array $written = [];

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

        /** The query as SQL text, as `$query . ' FOR UPDATE'` makes it: a marker that FakeDatabase reads back. */
        public function __toString(): string
        {
            self::$written[spl_object_id($this)] = $this;

            return '/*fake-query:' . spl_object_id($this) . '*/';
        }
    }

    /**
     * Two tables: the plugin's own row of #__extensions, whose custom_data holds the connection (writes are noted), and
     * J2Commerce's orders, of which the order's status is read under its row's lock (noted, as the transactions are).
     */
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

        /** A query, or SQL text made of one (a lock: SELECT ... FOR UPDATE). */
        public function setQuery($query): self
        {
            if (is_string($query) && preg_match('~/\*fake-query:(\d+)\*/~', $query, $match) === 1) {
                $this->query = FakeQuery::$written[(int) $match[1]] ?? null;

                if ($this->query !== null && str_contains($query, 'FOR UPDATE')) {
                    $this->lock($this->orderIdOf($this->query));
                }

                return $this;
            }

            $this->query = $query instanceof FakeQuery ? $query : null;

            return $this;
        }

        public function loadObject()
        {
            if ($this->query === null || $this->query->type !== 'select' || $this->query->table !== '`#__extensions`') {
                return null;
            }

            if (World::$extensionFails) {
                throw new \RuntimeException('The database is down in this check.');
            }

            $row = ['custom_data' => World::$customData, 'params' => json_encode((object) World::$extensionParams), 'extension_id' => 42];

            return (object) array_intersect_key($row, array_flip(array_map(static function ($column) {
                return trim((string) $column, '`');
            }, $this->query->columns)));
        }

        public function loadResult()
        {
            if ($this->query !== null && $this->query->table === '`#__j2commerce_orders`') {
                return World::$orders[$this->orderIdOf($this->query)]['order_state_id'] ?? null;
            }

            $row = (array) $this->loadObject();

            return $row === [] ? null : reset($row);
        }

        public function execute(): bool
        {
            if ($this->query !== null && $this->query->type === 'update') {
                if (World::$extensionWriteFails && $this->query->table === '`#__extensions`') {
                    throw new \RuntimeException('The database is down in this check.');
                }

                World::$dbWrites[]   = $this->query->sets;
                World::$dbWritesAt[] = count(World::$httpCalls);
            }

            return true;
        }

        public function transactionStart($asSavepoint = false): void
        {
            World::$transactions[] = 'start';
            World::$inTransaction  = true;
            World::$historyAtStart = count(World::$history);
        }

        public function transactionCommit($toSavepoint = false): void
        {
            World::$transactions[] = 'commit';
            World::$inTransaction  = false;
        }

        /** What the transaction wrote to the order's history is undone with it. */
        public function transactionRollback($toSavepoint = false): void
        {
            World::$transactions[] = 'rollback';
            World::$inTransaction  = false;
            World::$history        = array_slice(World::$history, 0, World::$historyAtStart);
        }

        /** The order a query names by its order_id. */
        private function orderIdOf(FakeQuery $query): string
        {
            foreach ($query->wheres as $where) {
                if (preg_match("/^`order_id` = '(.*)'$/s", (string) $where, $match) === 1) {
                    return str_replace("''", "'", $match[1]);
                }
            }

            return '';
        }

        /** An order's row locked: what another writer changed on it just before is in it from now on. */
        private function lock(string $orderId): void
        {
            World::$locks[] = $orderId;

            foreach (World::$onLock[$orderId] ?? [] as $field => $value) {
                World::$orders[$orderId][$field] = $value;
            }
        }
    }

    /**
     * Every call is noted, with its headers and its timeout; the first of World::$httpAnswers that fits answers it, and
     * none: there is no network.
     */
    final class FakeHttp
    {
        /**
         * @param array      $options    What HttpFactory::getHttp() was given: the transport's options among them.
         * @param array|null $transports The transports it was limited to, null for any.
         * @param string     $transport  The one it took.
         */
        public function __construct(private array $options = [], private ?array $transports = null,
            private string $transport = 'curl')
        {
        }

        public function get($url, $headers = [], $timeout = null)
        {
            return $this->call('GET', $url, null, $headers, $timeout);
        }

        public function post($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('POST', $url, $data, $headers, $timeout);
        }

        public function put($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('PUT', $url, $data, $headers, $timeout);
        }

        public function patch($url, $data, $headers = [], $timeout = null)
        {
            return $this->call('PATCH', $url, $data, $headers, $timeout);
        }

        public function delete($url, $headers = [], $timeout = null, $data = null)
        {
            return $this->call('DELETE', $url, $data, $headers, $timeout);
        }

        private function call(string $method, string $url, $body, array $headers, $timeout)
        {
            World::$httpCalls[] = [
                'method'           => $method,
                'url'              => $url,
                'body'             => $body,
                'headers'          => $headers,
                'timeout'          => $timeout,
                'connectTimeout'   => \defined('CURLOPT_CONNECTTIMEOUT')
                    ? ($this->options['transport.curl'][\CURLOPT_CONNECTTIMEOUT] ?? null)
                    : 'no curl',
                // As Joomla's transports read it: follow_location (true unless given), which a curl option of the same
                // meaning given in transport.curl overrides for curl.
                'followsRedirects' => (bool) ((\defined('CURLOPT_FOLLOWLOCATION')
                    ? ($this->options['transport.curl'][\CURLOPT_FOLLOWLOCATION] ?? null) : null)
                    ?? $this->options['follow_location'] ?? true),
                'transports'       => $this->transports ?? 'any',
                'transport'        => $this->transport,
            ];

            foreach (World::$httpAnswers as $index => $fit) {
                [$answerMethod, $part, $code, $answer] = $fit;

                if ($answerMethod !== $method || !str_contains($url, $part)
                    || (isset($fit[4]) && (World::$httpUses[$index] ?? 0) >= $fit[4])
                    || (isset($fit[5]) && ($headers['Authorization'] ?? null) !== $fit[5])) {
                    continue;
                }

                World::$httpUses[$index] = (World::$httpUses[$index] ?? 0) + 1;

                if (isset($fit[6])) {
                    World::$customData = json_encode(['connection' => $fit[6]]);
                }

                return (object) ['code' => $code, 'body' => $answer, 'headers' => []];
            }

            throw new \RuntimeException(World::$httpFailure);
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

namespace Joomla\CMS\Component {
    // com_j2commerce's params, where J2Commerce 6.2.3 and later keep the store's currency (config_currency)
    class ComponentHelper
    {
        public static array $params = [];
        public static bool $throws = false;

        public static function getParams(string $option): object
        {
            if (self::$throws) {
                throw new \RuntimeException('the component is not installed');
            }

            return new class(self::$params[$option] ?? []) {
                public function __construct(private array $values)
                {
                }

                public function get(string $key, $default = null)
                {
                    return $this->values[$key] ?? $default;
                }
            };
        }
    }
}

namespace Joomla\CMS\Uri {

    use PaymenthoodChecks\World;

    class Uri
    {
        /**
         * The application's own address, made, as Joomla makes it where configuration.php has no live_site, of the host
         * the request names: the administrator's is its folder of the site.
         */
        public static function base($pathonly = false)
        {
            $base = World::$client === 'administrator' ? World::$requestBase . 'administrator/' : World::$requestBase;

            return $pathonly ? '' : $base;
        }

        public static function root($pathonly = false, $path = null)
        {
            return $pathonly ? '' : World::$requestBase;
        }
    }
}

namespace Joomla\CMS\Router {

    /** Joomla's router: an address stays as it is (no SEF), its & made &amp; where xhtml is asked for, as Joomla does. */
    class Route
    {
        public static function _($url, $xhtml = true, $tls = 0, $absolute = false)
        {
            return $xhtml ? str_replace('&', '&amp;', (string) $url) : (string) $url;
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
        /**
         * As Joomla's: the first of the transports named that this server has, where some are named; else the first it has
         * in Joomla's own order, curl, then the others alphabetically (socket before stream). None, and it throws.
         */
        public static function getHttp($options = [], $adapters = null)
        {
            $limited = $adapters === null ? null : array_map('strtolower', (array) $adapters);
            $order   = $limited ?? ['curl', 'socket', 'stream'];
            $chosen  = array_values(array_intersect($order, \PaymenthoodChecks\World::$httpTransports))[0] ?? null;

            if ($chosen === null) {
                throw new \RuntimeException('No transport driver available.');
            }

            return new \PaymenthoodChecks\FakeHttp(is_array($options) ? $options : [], $limited, $chosen);
        }
    }
}

namespace Joomla\CMS\Session {

    use PaymenthoodChecks\World;

    /** Joomla's form token: whether the request carries it is what the case says. */
    class Session
    {
        public static function checkToken($method = 'post')
        {
            return World::$formTokenValid;
        }

        public static function getFormToken($forceNew = false)
        {
            return 'formtoken';
        }
    }
}

namespace Joomla\CMS\Form {

    /** Joomla's form field, as far as the plugin's fields need it to be declared: their logic is checked, not drawn. */
    abstract class FormField
    {
        protected $form;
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
            if (World::$historyFails) {
                throw new \RuntimeException('The history is not written in this check.');
            }

            World::$history[] = ['order_id' => $orderId, 'comment' => $comment, 'order_state_id' => $orderStateId];

            if (!World::$inTransaction) {
                World::$historyOutside++;
            }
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
