<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\job\contracts;

/**
 * Необязательная возможность транспорта: ответить, лежит ли в полосе
 * неподтверждённое сообщение запуска.
 *
 * Нужна только восстановлению запусков, потерявших сообщение: без точного
 * ответа «сообщения нет» перепубликация ожидающих строк плодит дубликаты.
 * Транспорт, который ответить не может, интерфейс не реализует или возвращает
 * null — тогда восстановление такие строки не трогает.
 */
interface JobMessageInspectorInterface
{
    /**
     * @return bool|null true — сообщение есть (ожидает или взято в работу),
     *                   false — сообщения точно нет, null — неизвестно
     */
    public function hasMessage(int $runId, string $queue): ?bool;
}
