<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use Staatic\Vendor\Psr\Log\LoggerInterface;
use RuntimeException;
use Staatic\WordPress\Logging\Contextable;
use Staatic\WordPress\Publication\Task\ConditionallyRestartableTaskInterface;
use Staatic\WordPress\Publication\Task\RestartableTaskInterface;
use Staatic\WordPress\Publication\Task\TaskInterface;
use Staatic\WordPress\Request\SignsLoopbackForCookieUser;
use Staatic\WordPress\Util\TimeLimit;
use Throwable;
use Staatic\Vendor\WP_Background_Process;

final class BackgroundPublisher extends WP_Background_Process
{
    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var PublicationRepository
     */
    private $publicationRepository;

    /**
     * @var PublicationTaskProvider
     */
    private $publicationTaskProvider;

    /**
     * @var RunnerLock
     */
    private $runnerLock;

    use SignsLoopbackForCookieUser;

    /** @var int Kept for third-party back-compat only; use ProcessTimeLimit::DEFAULT_PROCESS_TIME_LIMIT. */
    public const DEFAULT_PROCESS_TIME_LIMIT = ProcessTimeLimit::DEFAULT_PROCESS_TIME_LIMIT;

    private const RUNNER_LOCK_WAIT_SECONDS = 20;

    /** @var int */
    protected $timeout;

    /** @var bool */
    protected $setTimeLimitSuccess = \false;

    /** @var int */
    protected $queue_lock_time = 60;

    /** @var string */
    protected $prefix = 'staatic';

    /** @var string */
    protected $action = 'background_publisher';

    /** @var int */
    protected $cron_interval = 1;

    // Execute as quickly as possible...
    /**
     * @var Publication|null
     */
    protected $publication;

    /**
     * @var TaskInterface|null
     */
    protected $task;

    /** The chain this request starts when it dispatches from another handler's ajax request.
     * @var string|null */
    private $dispatchChainId;

    /**
     * @var bool
     */
    private $hasRunnerLock = \false;

    /**
     * @var bool
     */
    private $useTransientLock = \false;

    /**
     * @var bool
     */
    private $bypassDispatchLock = \false;

    public function __construct(
        LoggerInterface $logger,
        PublicationRepository $publicationRepository,
        PublicationTaskProvider $publicationTaskProvider,
        RunnerLock $runnerLock
    )
    {
        $this->logger = $logger;
        $this->publicationRepository = $publicationRepository;
        $this->publicationTaskProvider = $publicationTaskProvider;
        $this->runnerLock = $runnerLock;
        if (is_multisite()) {
            $this->prefix = sprintf('%d_%s', get_current_blog_id(), $this->prefix);
        }
        parent::__construct();
    }

    /**
     * @param Publication $publication
     */
    public function initiatePublication($publication): bool
    {
        if (!$publication->status()->isPending()) {
            $this->logger->notice(sprintf(
                /* translators: %s: Publication ID. */
                __('Ignoring publication #%s; publication already started', 'staatic'),
                $publication->id()
            ));

            return \false;
        }
        $this->logger->notice(__('Starting publication', 'staatic'), [
            'publicationId' => $publication->id()
        ]);
        $firstTask = $this->publicationTaskProvider->firstTask();
        $publication->markInProgress();
        $this->publicationRepository->update($publication);
        // A queued task left by an earlier publication would run against this publication.
        $this->delete_all();
        $this->push_to_queue($firstTask::name())->save();
        // The previous runner may still hold the lock while it finishes. The wake-up waits in handle().
        // That runner removes its healthcheck event when it completes; a cron list cached earlier in this
        // request would still show the event and dispatch() would then not schedule a new one.
        wp_cache_delete('cron', 'options');
        wp_cache_delete('alloptions', 'options');
        $this->dispatch(\true);

        return \true;
    }

    /**
     * The library checks the current ajax request's nonce against this process's action before
     * reading the chain id, and ends the request with a 403 on a mismatch. A publication started
     * from another ajax handler (on save or delete) would then never get its next task scheduled,
     * so only this process's own requests continue a chain; any other request starts one.
     */
    public function get_chain_id()
    {
        if (wp_doing_ajax() && ($_REQUEST['action'] ?? null) !== $this->identifier) {
            if ($this->dispatchChainId === null) {
                $this->dispatchChainId = wp_generate_uuid4();
            }

            return $this->dispatchChainId;
        }

        return parent::get_chain_id();
    }

    /**
     * @param Publication $publication
     */
    public function cancelPublication($publication)
    {
        // Bypass a possibly stale autoloaded-options cache entry; this runs in
        // a different process than the one progressing the publication.
        wp_cache_delete('alloptions', 'options');
        $currentPublicationId = get_option('staatic_current_publication_id');
        if (!$currentPublicationId || $currentPublicationId !== $publication->id()) {
            $this->logger->warning(__('Cannot cancel publication; publication has already finished', 'staatic'));

            return \false;
        }
        $this->logger->notice(__('Canceling publication', 'staatic'), [
            'publicationId' => $currentPublicationId
        ]);
        $this->cancel_process();
        $publication->markCanceled();
        $this->publicationRepository->update($publication);
        $this->publicationRepository->clearCurrentPublication($publication->id());

        return \true;
    }

    public function maybe_handle()
    {
        session_write_close();
        check_ajax_referer($this->identifier, 'nonce');
        $this->handle();

        return $this->maybe_wp_die();
    }

    protected function handle()
    {
        $acquired = $this->runnerLock->acquire(self::RUNNER_LOCK_WAIT_SECONDS);
        if ($acquired === \false) {
            return;
        }
        $this->hasRunnerLock = $acquired === \true;
        $this->useTransientLock = $acquired === null;
        if ($this->hasRunnerLock) {
            // The library normally ends the request with wp_die(), which bypasses finally.
            register_shutdown_function([$this->runnerLock, 'release']);
        }

        try {
            if ($this->useTransientLock && $this->runnerLock->isFree() === \false || parent::is_processing()) {
                return;
            }
            // Keep the library's AJAX preflight under the lock, including cancellation cleanup.
            if ($this->is_cancelled()) {
                $this->clear_scheduled_event();
                $this->delete_all();

                return;
            }
            if ($this->is_paused()) {
                $this->clear_scheduled_event();
                $this->paused();

                return;
            }
            if (!$this->is_queue_empty()) {
                $this->runPass();
            }
        } finally {
            $this->runnerLock->release();
            $this->hasRunnerLock = \false;
            $this->useTransientLock = \false;
        }
    }

    public function is_processing()
    {
        if ($this->bypassDispatchLock) {
            return \false;
        }
        if ($this->useTransientLock) {
            return parent::is_processing();
        }

        return $this->runnerLock->isFree() === \false || parent::is_processing();
    }

    public function dispatch($force = \false)
    {
        // The continuation may arrive before this pass releases the lock and can wait in handle().
        $previousBypass = $this->bypassDispatchLock;
        $this->bypassDispatchLock = $force || $this->hasRunnerLock;

        try {
            return parent::dispatch();
        } finally {
            $this->bypassDispatchLock = $previousBypass;
        }
    }

    public function lock_process($reset_start_time = \true)
    {
        if ($this->useTransientLock) {
            parent::lock_process($reset_start_time);
        } elseif ($reset_start_time) {
            // A named-lock pass only sets the library's clock, leaving the transient for fallback passes.
            $this->start_time = time();
        }
    }

    protected function unlock_process()
    {
        if ($this->useTransientLock) {
            return parent::unlock_process();
        }

        return $this;
    }

    private function runPass(): void
    {
        if ($this->useTransientLock) {
            $this->logger->warning(
                __('Could not acquire a database lock for the background publisher. Using the timed process lock for this pass.', 'staatic'),
                [
                'publicationId' => get_option('staatic_current_publication_id')
            ]
            );
        }
        $this->timeout = apply_filters(
            'staatic_publication_task_timeout',
            (int) get_option('staatic_background_process_timeout')
        );
        ignore_user_abort(\true);
        add_filter("{$this->identifier}_time_exceeded", [$this, 'timeExceeded']);
        if (TimeLimit::setTimeLimit($this->timeout)) {
            $this->queue_lock_time = $this->timeout;
            $this->setTimeLimitSuccess = \true;
            add_filter("{$this->identifier}_default_time_limit", [$this, 'processTimeLimit']);
        }
        $this->publication = null;
        parent::handle();
    }

    public function timeExceeded($return)
    {
        if ($return) {
            $this->logger->debug("Background processing: time exceeded; resuming task in new process.");
        }

        return $return;
    }

    public function processTimeLimit($timeLimit)
    {
        if ($this->setTimeLimitSuccess) {
            return ProcessTimeLimit::fromTimeout($this->timeout);
        }

        return $timeLimit;
    }

    /**
     * Task
     *
     * Override this method to perform any actions required on each
     * queue item. Return the modified item for further processing
     * in the next pass through. Or, return false to remove the
     * item from the queue.
     *
     * @param mixed $item Queue item to iterate over
     *
     * @return mixed
     */
    protected function task($taskName)
    {
        $this->verifyRunnerLock($taskName);
        $publicationId = get_option('staatic_current_publication_id');
        if (!$publicationId) {
            $this->logger->critical(sprintf(
                /* translators: %s: Publication task. */
                __('Current publication is unknown during task %s', 'staatic'),
                $taskName
            ));

            return \false;
        }
        $this->task = $this->publicationTaskProvider->getTask($taskName);
        if ($this->logger instanceof Contextable) {
            $this->logger->changeContext([
                'publicationId' => $publicationId,
                'task' => $taskName
            ]);
        }
        $this->publication = $this->publicationRepository->find($publicationId);
        $this->verifyRunnerLock($taskName);
        if ($this->publication === null) {
            $this->logger->critical(sprintf(
                /* translators: %s: Publication ID, %2$s: Publication task. */
                __('Unable to find publication #%1$s for task %2$s', 'staatic'),
                $publicationId,
                $taskName
            ));

            return \false;
        }
        if (!$this->publication->currentTask()) {
            $this->logger->info(sprintf(
                /* translators: %s: Publication ID, %2$s: Publication task. */
                __('Using publication task timeout value of %d seconds', 'staatic'),
                $this->timeout
            ));
        }
        if ($this->publication->exceedsTimeLimit()) {
            $this->handleFailure(
                new RuntimeException(__('The publication process took too long and was canceled.', 'staatic'))
            );

            return \false;
        }
        $onSubsequentTask = $taskName !== $this->publication->currentTask();
        if ($onSubsequentTask) {
            $this->publication->setCurrentTask($taskName);
            $this->publicationRepository->update($this->publication);
            $this->logger->info($this->task->description());
        } elseif (!$this->taskCanRestart($this->task, $this->publication)) {
            // Reaching the same task twice means the previous pass never reported back, so
            // whatever it was doing was cut short mid-flight. The cause is in the PHP error log,
            // not here: this guard only sees the aftermath, and exists to stop a task that
            // cannot resume from crashing over and over.
            $this->handleFailure(new RuntimeException(sprintf(
                /* translators: %s: Publication task. */
                __('The %s task was started again after the previous attempt ended unexpectedly ' . '(a fatal error, out of memory, or a timeout); check the PHP error log ' . 'for the cause. If the log shows the task ran out of time, raising ' . '"Publication Task Timeout" under Staatic > Settings > Advanced may help.', 'staatic'),
                $taskName
            )));

            return \false;
        }

        try {
            do_action('staatic_publication_task_any', $this->publication, $this->task, \true);
            if ($onSubsequentTask) {
                do_action_deprecated('staatic_publication_before_task', [[
                    'publication' => $this->publication,
                    'task' => $this->task
                ]], '1.4.4', 'staatic_publication_task_before');
                do_action('staatic_publication_task_before', $this->publication, $this->task);
            }
        } catch (Throwable $failure) {
            $this->handleFailure($failure);

            return \false;
        }

        try {
            // We are always on limited resources when using the background publisher.
            $taskFinished = $this->task->execute($this->publication, \true);
            $this->updatePublicationUnlessCanceled($this->publication);
        } catch (Throwable $failure) {
            $this->handleFailure($failure);

            return \false;
        }
        // If the task has not finished, restart task.
        if ($taskFinished === \false) {
            return $taskName;
        }

        try {
            do_action_deprecated('staatic_publication_after_task', [[
                'publication' => $this->publication,
                'task' => $this->task
            ]], '1.4.4', 'staatic_publication_task_after');
            do_action('staatic_publication_task_after', $this->publication, $this->task);
        } catch (Throwable $failure) {
            $this->handleFailure($failure);

            return \false;
        }
        // Otherwise find the next task.
        $nextTask = $this->publication->status()->isInProgress() ? $this->publicationTaskProvider->nextSupportedTask(
            $this->task,
            $this->publication
        ) : null;
        // Continue with next task or quit.
        if ($nextTask) {
            return $nextTask::name();
        }
        $this->logger->notice(__('Finished publication', 'staatic'), [
            'publicationId' => $publicationId
        ]);

        return \false;
    }

    private function verifyRunnerLock(string $taskName): void
    {
        if (!$this->hasRunnerLock || $this->runnerLock->isHeldByThisConnection()) {
            return;
        }
        $this->logger->warning(__('The background publisher lost its database lock. Stopping this pass.', 'staatic'), [
            'publicationId' => get_option('staatic_current_publication_id'),
            'task' => $taskName
        ]);
        // Returning a task result would let the library update the batch and dispatch again.
        wp_die();
        exit;
    }

    /**
     * Whether reaching this task a second time is a resumption rather than the aftermath of an
     * attempt that ended unexpectedly.
     *
     * Most tasks answer once, by their interface. A task that delegates to something chosen at
     * runtime — initiating a deployment resumes against Staatic Cloud and cannot resume against
     * Netlify, GitHub, AWS, SFTP or the filesystem — is asked per publication instead.
     * @param TaskInterface $task
     * @param Publication $publication
     */
    protected function taskCanRestart($task, $publication): bool
    {
        if (!$task instanceof ConditionallyRestartableTaskInterface) {
            return $task instanceof RestartableTaskInterface;
        }

        // This runs before the failure handling below, and the implementation belongs to the
        // task, which may be a third party's. An answer that throws is not an answer, and letting
        // it escape task() would leave the publication on this task for the queue to enter again
        // — the crash loop the guard exists to end. So it is caught and read as "cannot resume".
        try {
            return $task->isRestartable($publication);
        } catch (Throwable $failure) {
            $this->logger->warning(
                'Unable to determine whether the current task can resume; treating it as not resumable.',
                [
                'task' => $task::name(),
                'failure' => $failure
            ]
            );

            return \false;
        }
    }

    /**
     * @param Throwable $failure
     */
    protected function handleFailure($failure): void
    {
        $this->publicationRepository->clearCurrentPublication($this->publication->id());
        $this->publication->markFailed();
        $this->publicationRepository->update($this->publication);
        $this->logger->critical(sprintf(
            /* translators: 1: Publication task. */
            __('Publication failed during %1$s task', 'staatic'),
            $this->task::name()
        ), [
            'failure' => $failure
        ]);
    }

    /**
     * Complete
     *
     * Override if applicable, but ensure that the below actions are
     * performed, or, call parent::complete().
     */
    protected function complete()
    {
        parent::complete();
        if ($this->publication !== null) {
            $this->publicationRepository->clearCurrentPublication($this->publication->id());
        }
    }

    /**
     * @param Publication $publication
     */
    protected function updatePublicationUnlessCanceled($publication): void
    {
        if ($this->isPublicationCanceled($publication)) {
            return;
        }
        $this->publicationRepository->update($publication);
    }

    /**
     * @param Publication $publication
     */
    protected function isPublicationCanceled($publication): bool
    {
        $freshPublication = $this->publicationRepository->find($publication->id());

        return $freshPublication->status()->isCanceled();
    }
}
