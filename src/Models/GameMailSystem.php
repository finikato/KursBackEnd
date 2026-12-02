<?php
namespace Models;

use Core\Database;

class GameMailSystem {
    private \mysqli $db;

    public function __construct() {
        $this->db = Database::getConnection();
    }

    public function getAvailableRewards(): array {
        $check = $this->db->query("SELECT COUNT(*) as cnt FROM reward_templates");
        if ($check->fetch_assoc()['cnt'] == 0) {
            $this->db->query("INSERT INTO reward_templates (id, name, type, amount) VALUES 
                (1, 'Сундук с золотом', 'gold', 500), 
                (2, 'Мешок золота', 'gold', 1500), 
                (3, 'Опыт', 'exp', 100),
                (4, 'Эпический предмет', 'item', 1), 
                (5, 'Зелье здоровья', 'item', 5)
            ");
        }
        return $this->db->query("SELECT * FROM reward_templates ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
    }

    public function findPlayerByIdOrEmail(string $search): ?array {
        if (is_numeric($search)) {
            $stmt = $this->db->prepare("SELECT id, name, email FROM users WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $search);
        } else {
            $stmt = $this->db->prepare("SELECT id, name, email FROM users WHERE email = ? LIMIT 1");
            $stmt->bind_param('s', $search);
        }
        $stmt->execute();
        return $stmt->get_result()->fetch_assoc() ?: null;
    }

    public function sendSystemMail(int $receiverId, string $subject, string $body, array $rewardIds): bool {
        $stmt = $this->db->prepare("INSERT INTO mail_messages (sender_id, receiver_id, subject, body) VALUES (NULL, ?, ?, ?)");
        $stmt->bind_param('iss', $receiverId, $subject, $body);
        if (!$stmt->execute()) return false;
        
        $messageId = $this->db->insert_id;
        $stmt2 = $this->db->prepare("INSERT INTO mail_attachments (message_id, reward_id) VALUES (?, ?)");
        
        foreach ($rewardIds as $rewardId) {
            $stmt2->bind_param('ii', $messageId, $rewardId);
            $stmt2->execute();
        }
        return true;
    }

    public function sendPlayerMail(int $senderId, int $receiverId, string $subject, string $body): bool {
        $stmt = $this->db->prepare("INSERT INTO mail_messages (sender_id, receiver_id, subject, body) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('iiss', $senderId, $receiverId, $subject, $body);
        return $stmt->execute();
    }

    public function getInbox(int $userId): array {
        $stmt = $this->db->prepare("
            SELECT m.*, u.name as sender_name, u.email as sender_email, u.avatar as sender_avatar,
                   (SELECT GROUP_CONCAT(CONCAT(r.name, ' (', r.amount, ')')) 
                    FROM mail_attachments a 
                    JOIN reward_templates r ON a.reward_id = r.id 
                    WHERE a.message_id = m.id) as rewards_list
            FROM mail_messages m
            LEFT JOIN users u ON m.sender_id = u.id
            WHERE m.receiver_id = ? AND m.is_claimed = FALSE
            ORDER BY m.created_at DESC
        ");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function getMessageRewards(int $messageId): array {
        $stmt = $this->db->prepare("SELECT r.name, r.amount, r.type FROM reward_templates r JOIN mail_attachments a ON r.id = a.reward_id WHERE a.message_id = ?");
        $stmt->bind_param('i', $messageId);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function claimReward(int $messageId, int $userId): array { #метод получения наград из письма
        #проверяем, существует ли письмо, что оно принадлежит этому пользователю и ещё не получено
        $stmt = $this->db->prepare("SELECT * FROM mail_messages WHERE id = ? AND receiver_id = ? AND is_claimed = FALSE");
        $stmt->bind_param('ii', $messageId, $userId); #подставляем параметры в запрос
        $stmt->execute(); #выполняем запрос
        #если база данных не вернула ни одной строки - возвращаем ошибку
        if (!$stmt->get_result()->fetch_assoc()) return ['error' => 'Награда уже получена'];
        
        #получаем список наград, прикреплённых к письму
        $stmtR = $this->db->prepare("SELECT r.* FROM reward_templates r JOIN mail_attachments a ON r.id = a.reward_id WHERE a.message_id = ?");
        $stmtR->bind_param('i', $messageId); #подставляем параметры в запрос
        $stmtR->execute(); #выполняем запрос
        $rewards = $stmtR->get_result()->fetch_all(MYSQLI_ASSOC);#сохраняем все найденные награды в массив
        if (empty($rewards)) return ['error' => 'Нет вложений'];#если вложений нет - возвращаем ошибку

        $this->db->begin_transaction(); #начинаем транзакцию
        try {
            #инициализируем переменные для подсчёта суммы золота, опыта и списка предметов
            $totalGold = 0; $totalExp = 0; $items = [];
            foreach ($rewards as $r) {#перебираем каждую награду и брибавляем её к общей сумме
                if ($r['type'] === 'gold') $totalGold += $r['amount'];
                if ($r['type'] === 'exp') $totalExp += $r['amount'];
                if ($r['type'] === 'item') $items[] = $r['name'];
            }

            #если есть золото к начислению, обновляем баланс пользователя в БД.
            if ($totalGold > 0) {
                $stmtG = $this->db->prepare("UPDATE users SET gold = gold + ? WHERE id = ?");
                $stmtG->bind_param('ii', $totalGold, $userId);
                $stmtG->execute();
            }
            
            #если есть опыт к начислению, запускаем логику повышения уровня
            if ($totalExp > 0) {
                # получаем текущий уровень и опыт пользователя
                $stmtU = $this->db->prepare("SELECT level, exp FROM users WHERE id = ?");
                $stmtU->bind_param('i', $userId);
                $stmtU->execute();
                $ud = $stmtU->get_result()->fetch_assoc();
                
                #приводим к целым числам для безопасного расчета
                $lvl = (int)$ud['level'];
                $exp = (int)$ud['exp'] + $totalExp; #новый общий опыт
                $needed = round(100 * pow(1.2, $lvl - 1)); #кол-во опыта на следующий луч
                
                while ($exp >= $needed) { #пока накопленного уровня хватает для повышения уровня
                    $exp -= $needed; #вычитаем порог сгоревшего уровня
                    $lvl++; #повышаем уровень
                    $needed = round(100 * pow(1.2, $lvl - 1)); #рассчитываем порог для нового уровня
                }
                
                #записываем обновленный уровень и остаток опыта в БД
                $stmtUpd = $this->db->prepare("UPDATE users SET level = ?, exp = ? WHERE id = ?");
                $stmtUpd->bind_param('iii', $lvl, $exp, $userId); #подставляем параметры
                $stmtUpd->execute(); #выполняем запрос
            }

            if (!empty($items)) { #если есть предметы, добавляем в инвентарь
                foreach ($rewards as $r) {
                    if ($r['type'] === 'item') {#если предмет уже есть в инвентаре, увеличиваем его количество, иначе создаем новую запись
                        $stmtInv = $this->db->prepare("
                            INSERT INTO user_inventory (user_id, item_name, quantity) 
                            VALUES (?, ?, ?) 
                            ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)
                        ");
                        $stmtInv->bind_param('isi', $userId, $r['name'], $r['amount']); #подставляем параметры в запрос
                        $stmtInv->execute(); #выполняем запрос
                    }
                }
            }

            #отмечаем письмо как прочитанное и полученное, чтобы его нельзя было получить повторно.
            $stmtC = $this->db->prepare("UPDATE mail_messages SET is_claimed = TRUE, is_read = TRUE WHERE id = ?");
            $stmtC->bind_param('i', $messageId); #подставляем параметры в запрос
            $stmtC->execute(); #выполняем запрос

            #Фиксация транзакции. Если скрипт дошел до этой строки без ошибок, все изменения сохраняются в БД
            $this->db->commit();
            
            #формируем сообщение об успешном получении наград для пользователя
            $msg = "Получено: ";
            if ($totalGold > 0) $msg .= "{$totalGold} золота; ";
            if ($totalExp > 0) $msg .= "{$totalExp} опыта; ";
            if (!empty($items)) $msg .= implode(', ', $items);
            return ['success' => $msg];
        } catch (\Exception $e) {#если во время выполнения блока try произошла ошибка
            //откатываем все изменения, чтобы не было потери наград
            $this->db->rollback();
            return ['error' => 'Ошибка начисления'];
        }
    }

    public function deletePlayerMail(int $messageId, int $userId): bool {
        $stmt = $this->db->prepare("DELETE FROM mail_messages WHERE id = ? AND receiver_id = ? AND sender_id IS NOT NULL");
        $stmt->bind_param('ii', $messageId, $userId);
        $stmt->execute();
        return $stmt->affected_rows > 0;
    }

    public function getUserInventory(int $userId): array {
        $stmt = $this->db->prepare("SELECT item_name, quantity FROM user_inventory WHERE user_id = ? ORDER BY item_name ASC");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}