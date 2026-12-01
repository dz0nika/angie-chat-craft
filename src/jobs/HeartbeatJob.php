<?php

namespace Dz0nika\AngieChatCraft\jobs;

use Craft;
use craft\db\Query;
use craft\queue\BaseJob;
use craft\queue\Queue;
use Dz0nika\AngieChatCraft\AngieChat;

/**
 * Tells the backend, through the queue, that this store and its queue run. A
 * stopped queue stops this too, and the missing heartbeat raises the alert.
 * Also sends the store's shipping facts and takes settings back.
 */
class HeartbeatJob extends BaseJob
{
    public const SKIP_FIELDS = 'angie-chat:skip-fields';

    public function execute($queue): void
    {
        if (! AngieChat::$plugin) {
            return;
        }

        try {
            $response = AngieChat::$plugin->getApi()->heartbeat([
                'plugin_version' => AngieChat::$plugin->getVersion(),
                'craft_version' => Craft::$app->getVersion(),
                'queue' => $this->queueState(),
                'fields' => $this->fields(),
                'facts' => AngieChat::$plugin->getStoreFacts()->facts(),
            ]);

            $skip = $response['settings']['skip_fields'] ?? [];
            Craft::$app->getCache()->set(self::SKIP_FIELDS, is_array($skip) ? array_values(array_filter($skip, 'is_string')) : []);
        } catch (\Throwable $e) {
            // Not worth a failed job: the next one comes in a few hours.
            Craft::warning('Angie Chat: heartbeat failed: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** Our own jobs that failed, and how long the oldest job of any kind has waited. */
    private function queueState(): ?array
    {
        $queue = Craft::$app->getQueue();
        if (! $queue instanceof Queue) {
            return null; // Redis, SQS…: only the heartbeat itself tells
        }

        $oldest = (new Query())->from($queue->tableName)
            ->where(['fail' => false, 'dateReserved' => null, 'delay' => 0])->min('[[timePushed]]');

        return [
            'failed' => (int) (new Query())->from($queue->tableName)->where(['fail' => true])
                ->andWhere(['like', 'description', 'Angie Chat:%', false])->count(),
            'waiting' => (int) $queue->getTotalWaiting(),
            'oldest_waiting_minutes' => $oldest ? (int) max(0, floor((time() - (int) $oldest) / 60)) : 0,
        ];
    }

    /** Field handles, so fields that only hold template settings can be left out of the sync. */
    private function fields(): array
    {
        return array_slice(array_map(fn ($field) => [
            'handle' => mb_substr((string) $field->handle, 0, 100),
            'name' => mb_substr((string) $field->name, 0, 100),
            'type' => mb_substr((new \ReflectionClass($field))->getShortName(), 0, 60),
        ], Craft::$app->getFields()->getAllFields(false)), 0, 400);
    }

    protected function defaultDescription(): ?string
    {
        return 'Angie Chat: Report store status';
    }
}
