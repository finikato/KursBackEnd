<?php

require_once __DIR__ . '/../src/Core/Database.php';
require_once __DIR__ . '/../src/Core/Session.php';
require_once __DIR__ . '/../src/Models/User.php';
require_once __DIR__ . '/../src/Models/GameMailSystem.php';

use Core\Database;
use Models\User;
use Models\GameMailSystem;

echo "Запуск интеграционных тестов\n\n";

$db = Database::getConnection();
$mailSystem = new GameMailSystem();
$passed = 0;
$failed = 0;

function assertTest($condition, $testName) {
    global $passed, $failed;
    if ($condition) {
        echo "V [Пройдено] $testName\n";
        $passed++;
    } else {
        echo "X [Провал] $testName\n";
        $failed++;
    }
}

//Тест 1: Создание и авторизация пользователя
$testEmail = 'test_' . time() . '@mail.ru';
User::create('TestUser', $testEmail, 'password123');
$user = User::authenticate($testEmail, 'password123');
assertTest($user !== null && $user['email'] === $testEmail, "Авторизация пользователя");

//Тест 2: Начисление награды и защита от дублей
//Создаем письмо с наградой
$stmt = $db->prepare("INSERT INTO mail_messages (sender_id, receiver_id, subject, body) VALUES (NULL, ?, 'Test Reward', 'Test Body')");
$stmt->bind_param('i', $user['id']);
$stmt->execute();
$messageId = $db->insert_id;

//Прикрепляем награду(ID=3 - сундук с золотом)
$stmt = $db->prepare("INSERT INTO mail_attachments (message_id, reward_id) VALUES (?, 1)");
$stmt->bind_param('i', $messageId);
$stmt->execute();

//Получаем награду в первый раз
$result1 = $mailSystem->claimReward($messageId, $user['id']);
assertTest(isset($result1['success']), "Успешное получение награды");

//Получаем награду во второй раз(ожидаем ошибку)
$result2 = $mailSystem->claimReward($messageId, $user['id']);
assertTest(isset($result2['error']) && $result2['error'] === 'Награда уже получена', "Защита от повторного получения награды");

//Тест 3: Начисление опыта и повышение уровня
//Создаем письмо с опытом
$stmt = $db->prepare("INSERT INTO mail_messages (sender_id, receiver_id, subject, body) VALUES (NULL, ?, 'Test Exp', 'Test Body')");
$stmt->bind_param('i', $user['id']);
$stmt->execute();
$messageId2 = $db->insert_id;

//Прикрепляем награду(ID=3 - опыт)
$stmt = $db->prepare("INSERT INTO mail_attachments (message_id, reward_id) VALUES (?, 3)");
$stmt->bind_param('i', $messageId2);
$stmt->execute();

//Получаем опыт
$mailSystem->claimReward($messageId2, $user['id']);

//Проверяем, что опыт начислился
$updatedUser = User::getById($user['id']);
assertTest($updatedUser['exp'] > 0 || $updatedUser['level'] > 1, "Начисление опыта и повышение уровня");

//Удаляем тестового пользователя
$db->query("DELETE FROM users WHERE id = {$user['id']}");

echo "\nРезультаты\n";
echo "Пройдено: $passed\n";
echo "Провалено: $failed\n";