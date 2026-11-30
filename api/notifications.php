<?php
if (session_status() === PHP_SESSION_NONE && !headers_sent()) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class NotificationsApi
{
    private PDO $db;
    private array $actor;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->actor = get_current_actor($db);
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();
        try {
            return match ($action) {
                'list' => $this->listing($data),
                'count' => $this->countUnread(),
                'mark_read' => $this->markRead($data),
                'mark_all_read' => $this->markAllRead(),
                default => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log('NotificationsApi::handle error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not load notifications.'];
        }
    }

    private function userId(): int { return (int)($this->actor['id'] ?? 0); }

    private function countUnread(): array
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $stmt->execute([$this->userId()]);
        return ['success' => true, 'count' => (int)$stmt->fetchColumn()];
    }

    private function listing(array $data): array
    {
        $unreadOnly = !empty($data['unread']) || (($data['filter'] ?? '') === 'unread');
        $limit = max(1, min(100, (int)($data['limit'] ?? 30)));
        $sql = 'SELECT id, title, message, channel, link_url, is_read, sent_at FROM notifications WHERE user_id = ?';
        if ($unreadOnly) $sql .= ' AND is_read = 0';
        $sql .= ' ORDER BY sent_at DESC, id DESC LIMIT ' . $limit;
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->userId()]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['is_read'] = (bool)$row['is_read'];
            $row['time_display'] = format_datetime($row['sent_at']);
        }
        unset($row);
        $count = $this->countUnread();
        return ['success' => true, 'data' => $rows, 'unread_count' => $count['count']];
    }

    private function markRead(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) return ['success' => false, 'message' => 'Notification ID is required.'];
        $stmt = $this->db->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $this->userId()]);
        if (!$stmt->rowCount()) {
            $check = $this->db->prepare('SELECT id FROM notifications WHERE id = ? AND user_id = ?');
            $check->execute([$id, $this->userId()]);
            if (!$check->fetchColumn()) return ['success' => false, 'message' => 'Notification not found.'];
        }
        return ['success' => true, 'message' => 'Notification marked as read.', 'count' => $this->countUnread()['count']];
    }

    private function markAllRead(): array
    {
        $stmt = $this->db->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
        $stmt->execute([$this->userId()]);
        return ['success' => true, 'message' => 'All notifications marked as read.', 'count' => 0];
    }
}

$api = new NotificationsApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    echo json_encode($api->handle((string)($data['action'] ?? 'list'), $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
