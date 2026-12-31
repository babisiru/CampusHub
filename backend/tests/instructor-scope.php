<?php
// Standalone regression test for instructor offering parameter binding.
if (PHP_SAPI !== 'cli') exit(1);
final class Auth {
    public static string $currentRole = 'instructor';
    public static function role() { return self::$currentRole; }
    public static function requireUser() { return ['id'=>42]; }
    public static function requireRole(...$roles) { return ['id'=>42]; }
    public static function requireHodDepartment() { return 7; }
}
final class Request {
    public function queryInt($key) { return in_array($key, ['offering_id','category_id'], true) ? 9 : null; }
    public function queryStr($key) { return $key === 'status' ? 'published' : ($key === 'q' ? 'test' : ''); }
}
final class CapturedResponse extends Exception {}
final class Response {
    public static function json($data) { throw new CapturedResponse(); }
}
final class Database {
    public static array $offerings = [];
    public static int $queries = 0;
    private static function check($sql, $types, $params) {
        self::$queries++;
        if (substr_count($sql, '?') !== strlen($types) || strlen($types) !== count($params)) {
            throw new RuntimeException('Parameter binding mismatch: ' . $sql);
        }
    }
    public static function rows($sql, $types='', $params=[]) {
        self::check($sql, $types, $params);
        if (str_starts_with($sql, 'SELECT offering_id FROM instructor_course_assignments')) {
            return array_map(fn($id)=>['offering_id'=>$id], self::$offerings);
        }
        return [];
    }
    public static function value($sql, $types='', $params=[]) {
        self::check($sql, $types, $params);
        return 0;
    }
}
require dirname(__DIR__) . '/controllers/InstructorController.php';
$controller = new InstructorController();
foreach (['instructor','hod','admin'] as $role) {
    Auth::$currentRole = $role;
    foreach ([[], [1], [1,2,3]] as $ids) {
        Database::$offerings = $ids;
        foreach (['overview','offeringsIndex','materialsIndex','assignmentsIndex'] as $method) {
            try { $controller->$method(new Request()); }
            catch (CapturedResponse $e) { continue; }
            throw new RuntimeException('Expected a response from ' . $method);
        }
    }
}
echo "Instructor scope tests passed (" . Database::$queries . " queries).\n";
