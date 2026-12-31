<?php
/**
 * REST route namespace: the plugin's own constant is REST_NAMESPACE (a class constant named NAMESPACE is
 * deprecated from PHP 8.6); the core registrar is read by its new name first and by the old name only when
 * the new one is missing (YS CART 3.0.5 and 3.0.6 only have the old name). Fixtures only.
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest {
    // Stand-ins for the controllers the routes point at (the test only records which routes get registered).
    final class JobController {}
    final class PackageController {}
    final class BackupController {}
    final class StorageController {}
}

namespace Fixture {
    final class OnlyOld { public const NAMESPACE = '/core-old/v1/'; }
    final class OnlyNew { public const REST_NAMESPACE = 'core-new/v1'; }
    final class Both { public const REST_NAMESPACE = 'core-new/v1'; public const NAMESPACE = 'core-old/v1'; }
    final class Neither { public const OTHER = 'core-other/v1'; }
    final class NewBlank { public const REST_NAMESPACE = '//'; public const NAMESPACE = 'core-old/v1'; }
}

namespace YangSheep\Ecommerce\Api\Admin {
    // Declared only when the test asks for it, so apiPath() can be read without and with a core registrar.
    function declareCoreRegistrar(): void
    {
        final class YSAdminRouteRegistrar { public const REST_NAMESPACE = '/core-new/v1/'; }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');

    use YangSheep\YsCartWooImport\Rest\RestController;

    $GLOBALS['routes'] = [];
    function register_rest_route(string $namespace, string $route, array $args = []): bool
    {
        $GLOBALS['routes'][] = $namespace . '|' . $route;
        return true;
    }

    require dirname(__DIR__, 2) . '/src/Rest/RestController.php';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $namespaces = static function (): array {
        return array_values(array_unique(array_map(static fn (string $r): string => explode('|', $r)[0], $GLOBALS['routes'])));
    };
    $registerWith = static function (string $registrar) use ($namespaces): array {
        $GLOBALS['routes'] = [];
        $warnings = [];
        set_error_handler(static function (int $no, string $message) use (&$warnings): bool { $warnings[] = $message; return true; });
        try {
            (new RestController())->registerCoreRoutes($registrar);
        } finally {
            restore_error_handler();
        }
        return [$namespaces(), $GLOBALS['routes'], $warnings];
    };

    // ── own constant ──
    check(defined(RestController::class . '::REST_NAMESPACE') && RestController::REST_NAMESPACE === 'ys-cart-wc-import/v1', 'RN1 the plugin keeps its route namespace under REST_NAMESPACE, same value');
    check(!defined(RestController::class . '::NAMESPACE'), 'RN2 the plugin class has no constant named NAMESPACE any more');

    // ── core registrar ──
    [$ns, $routes, $warn] = $registerWith(\Fixture\OnlyOld::class);
    check($ns === ['core-old/v1'] && in_array('core-old/v1|/admin/woocommerce-import/capabilities', $routes, true) && $warn === [], 'RN3 a core with only the old name: routes go under its namespace (slashes trimmed)');
    [$ns, $routes, $warn] = $registerWith(\Fixture\OnlyNew::class);
    check($ns === ['core-new/v1'] && in_array('core-new/v1|/admin/woocommerce-import/export-jobs', $routes, true) && $warn === [], 'RN4 a core with only the new name: routes go under the new name');
    [$ns, , $warn] = $registerWith(\Fixture\Both::class);
    check($ns === ['core-new/v1'] && $warn === [], 'RN5 a core with both names: the new name is used');
    [$ns, $routes, $warn] = $registerWith(\Fixture\Neither::class);
    check($routes === [] && $warn === [], 'RN6 a registrar with neither name: nothing is registered and nothing is raised');
    [$ns, $routes, $warn] = $registerWith(\Fixture\NewBlank::class);
    check($routes === [] && $warn === [], 'RN7 the new name is there but blank: nothing is registered (the old name is only read when the new one is missing)');
    [$ns, $routes, $warn] = $registerWith('Fixture\\Missing');
    check($routes === [] && $warn === [], 'RN8 a registrar class that does not exist: nothing is registered');

    // ── fallback routes and the path the admin page uses ──
    $GLOBALS['routes'] = [];
    $controller = new RestController();
    $controller->registerFallbackRoutes();
    check($namespaces() === ['ys-cart-wc-import/v1'] && in_array('ys-cart-wc-import/v1|/capabilities', $GLOBALS['routes'], true), 'RN9 without the core the fallback routes use the plugin namespace with no prefix');
    $GLOBALS['routes'] = [];
    $controller->registerCoreRoutes(\Fixture\OnlyNew::class);
    check($GLOBALS['routes'] === [], 'RN10 routes are registered once per controller');
    check(RestController::apiPath() === '/ys-cart-wc-import/v1', 'RN11 without the core registrar the admin page talks to the plugin namespace');
    \YangSheep\Ecommerce\Api\Admin\declareCoreRegistrar();
    check(RestController::apiPath() === '/core-new/v1/admin/woocommerce-import', 'RN12 with a core registrar that only has the new name the admin page talks to the core route');

    echo "REST namespace: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
