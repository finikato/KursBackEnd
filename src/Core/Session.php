<?php
namespace Core;

use SessionHandlerInterface;

class DBSessionHandler implements SessionHandlerInterface {
    public function open(string $p, string $n): bool { return true; } #вызывается при старте сессии
    public function close(): bool { return true; } #вызывается при завершении работы с сессией
    public function read(string $id): string|false { #чтение данных сессии по её ID
        $db = Database::getConnection(); #получаем соединение с БД
        $s = $db->prepare("SELECT data FROM sessions WHERE id=?"); #подготавливаем sql запрос
        $s->bind_param('s', $id); #подставляем параметры в запрос
        $s->execute(); #выполняем запрос
        $row = $s->get_result()->fetch_assoc(); #считываем строку результата
        return $row['data'] ?? ''; #если сессии нет, возвращаем пустую строку
    }
    public function write(string $id, string $data): bool { #запись данных сессии
        $db = Database::getConnection(); 
        $uid = $_SESSION['user_id'] ?? null; #записываем ID пользователя, если он авторизован
        #создание или обновление записи
        $s = $db->prepare("INSERT INTO sessions(id,user_id,data) VALUES(?,?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),data=VALUES(data)");
        $s->bind_param('sis', $id, $uid, $data);
        return $s->execute();
    }
    public function destroy(string $id): bool { #удаление сессии(при выходе из аккаунта)
        $db = Database::getConnection(); 
        $s = $db->prepare("DELETE FROM sessions WHERE id=?"); #готовим запрос на удаление
        $s->bind_param('s', $id); 
        return $s->execute(); 
    }
    public function gc(int $t): int|false { #удаляем сессии, не обновлявшиеся дольше $t секунд
        $db = Database::getConnection(); 
        $s = $db->prepare("DELETE FROM sessions WHERE updated_at < NOW()-INTERVAL ? SECOND"); #готовим запрос на удаление
        $s->bind_param('i', $t); 
        $s->execute(); 
        return $s->affected_rows; #возвращаем число удалённых записей
    }
}

class Session {
    public static function start(): void {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        session_set_save_handler(new DBSessionHandler(), true);
        session_set_cookie_params(['httponly'=>true, 'samesite'=>'Lax', 'path'=>'/']);
        session_name('APPSESSID');
        session_start();
    }

    public static function get(string $key): mixed {
        return $_SESSION[$key] ?? null;
    }

    public static function set(string $key, mixed $value): void {
        $_SESSION[$key] = $value;
    }

    public static function destroy(): void {
        $_SESSION = [];
        session_destroy();
    }
}