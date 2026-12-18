<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Rest;

use Staatic\WordPress\Module\ModuleInterface;
use Staatic\WordPress\Publication\Publication;
use Staatic\WordPress\Publication\PublicationManager;
use Staatic\WordPress\Publication\PublicationRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Starts a publication as the Publish button does: one at a time, no queue. */
final class PublicationsEndpoint implements ModuleInterface
{
    /**
     * @var PublicationManager
     */
    private $publicationManager;

    /**
     * @var PublicationRepository
     */
    private $publicationRepository;

    public const REST_NAMESPACE = 'staatic/v1';

    public const ENDPOINT = '/publications';

    /** @internal For Staatic Premium's changes-only type; not a public extension point. */
    public const TYPES_FILTER = 'staatic_rest_publication_types';

    private const DEFAULT_TYPE = 'full';

    public function __construct(PublicationManager $publicationManager, PublicationRepository $publicationRepository)
    {
        $this->publicationManager = $publicationManager;
        $this->publicationRepository = $publicationRepository;
    }

    public function hooks(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::ENDPOINT, [[
            'methods' => 'POST',
            'callback' => [$this, 'render'],
            'permission_callback' => [$this, 'permissionCallback'],
            'args' => []
        ]]);
    }

    /**
     * @param WP_REST_Request $request
     */
    public function render($request)
    {
        // WordPress parses JSON only with a JSON content type; otherwise "type" would silently default.
        if (trim(
            (string) $request->get_body()
        ) !== '' && $request->get_json_params() === null && !$request->get_body_params()) {
            return new WP_Error('staatic_invalid_body', __('Send the request body as JSON with the header Content-Type: application/json.', 'staatic'), [
                'status' => 400
            ]);
        }
        $unknownParams = array_values(
            array_filter(array_map('strval', array_keys($request->get_params())), function (string $name) : bool {
            return $name !== 'type' && $name !== 'rest_route' && strncmp($name, '_', strlen('_')) !== 0;
        })
        );
        if ($unknownParams) {
            return new WP_Error('staatic_unknown_parameter', __('The request contains parameters this endpoint does not accept.', 'staatic'), [
                'status' => 400,
                'params' => $unknownParams
            ]);
        }
        $type = $request->get_param('type') ?? self::DEFAULT_TYPE;
        $creators = $this->creators();
        if (!is_string($type) || !isset($creators[$type])) {
            return new WP_Error('staatic_publication_type_unavailable', $type === 'partial' ? __('Publishing changes only needs Staatic Premium with an active subscription.', 'staatic') : __('This publication type is not available.', 'staatic'), [
                'status' => 400,
                'availableTypes' => array_keys($creators)
            ]);
        }
        if ($this->publicationManager->isPublicationInProgress()) {
            return $this->inProgressError();
        }
        $publication = $creators[$type]();
        if (!$this->publicationManager->claimPublication($publication)) {
            $this->publicationManager->cancelPublication($publication);

            return $this->inProgressError();
        }
        $this->publicationManager->initiateBackgroundPublisher($publication);

        return new WP_REST_Response([
            'publication' => $this->describe($publication)
        ], 202);
    }

    /** @return array<string, callable(): Publication> */
    private function creators(): array
    {
        $creators = apply_filters(self::TYPES_FILTER, [
            self::DEFAULT_TYPE => function () : Publication {
                        return $this->publicationManager->createPublication();
                    }
        ]);

        return array_filter(is_array($creators) ? $creators : [], 'is_callable');
    }

    private function inProgressError(): WP_Error
    {
        $currentId = $this->publicationManager->currentPublicationId();
        // A claim can also fail on a database error, with nothing running: there is nothing to wait for.
        if ($currentId === null) {
            return new WP_Error('staatic_publication_not_started', __('The publication could not be started. Please try again.', 'staatic'), [
                'status' => 503
            ]);
        }
        $current = $this->publicationRepository->find($currentId);

        return new WP_Error('staatic_publication_in_progress', __('Another publication is in progress.', 'staatic'), [
            'status' => 409,
            'publication' => $current ? $this->describe($current) : [
                'id' => $currentId
            ]
        ]);
    }

    private function describe(Publication $publication): array
    {
        return [
            'id' => $publication->id(),
            'type' => $publication->type()->type(),
            'status' => $publication->status()->status(),
            'dateCreated' => $publication->dateCreated()->format('c')
        ];
    }

    /**
     * @param WP_REST_Request $request
     */
    public function permissionCallback($request)
    {
        return current_user_can('staatic_publish');
    }
}
