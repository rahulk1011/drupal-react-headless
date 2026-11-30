<?php

namespace Drupal\apiauth\Plugin\rest\resource;

use Drupal\rest\Plugin\ResourceBase;
use Psr\Log\LoggerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Drupal\node\Entity\Node;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a resource to get view modes by entity and bundle.
 * @RestResource(
 *   id = "eventedit_rest",
 *   label = @Translation("Event Edit API"),
 *   uri_paths = {
 *     "create" = "/api/v1/edit-event",
 *   }
 * )
 */

class EventEdit extends ResourceBase {
	/**
	 * A current user instance which is logged in the session.
	 * @var \Drupal\Core\Session\AccountProxyInterface
	 */
	protected $loggedUser;

	/**
	 * Constructs a Drupal\rest\Plugin\ResourceBase object.
	 */
	public function __construct(array $config, $module_id, $module_definition, array $serializer_formats, LoggerInterface $logger, AccountProxyInterface $current_user) {
		parent::__construct($config, $module_id, $module_definition, $serializer_formats, $logger);
		$this->loggedUser = $current_user;
	}

	/**
	 * {@inheritdoc}
	 */
	public static function create(ContainerInterface $container, array $config, $module_id, $module_definition) {
		return new static(
			$config,
			$module_id,
			$module_definition,
			$container->getParameter('serializer.formats'),
			$container->get('logger.factory')->get('events_edit_api'),
			$container->get('current_user')
		);
	}

	/**
	 * Responds to EDIT Event requests
	 */
	public function post(Request $request) {
		if ($this->loggedUser->isAnonymous()) {
			return new JsonResponse([
				'status' => 'Error',
				'message' => 'Authentication required to create tasks.',
			], 403);
		}

		try {
			$data = json_decode($request->getContent(), TRUE) ?: [];
			$node_id = $data['node_id'];
			if (empty($node_id)) {
				\Drupal::logger('events_edit_api')->error('Event ID is missing');
				return new JsonResponse([
					'status' => 'Error',
					'message' => 'Node ID is required.',
				], 400);
			} else {
				$node = Node::load($node_id);
				if (!$node || $node->getType() !== 'event') {
					\Drupal::logger('events_edit_api')->error('Event is not found with ID ' . $node_id);
					return new JsonResponse([
						'status' => 'Error',
						'message' => 'Event not found with ID ' . $node_id . '.',
					], 404);
				} else {
					if (isset($data['title'])) {
						$node->set('title', $data['title']);
					}
					if (isset($data['description'])) {
						$node->set('field_description', $data['description']);
					}
					if (isset($data['event_date'])) {
						$node->set('field_event_date', $data['event_date']);
					}
					if (isset($data['location'])) {
						$node->set('field_location', $data['location']);
					}
					if (isset($data['max_attendees'])) {
						$node->set('field_max_attendees', $data['max_attendees']);
					}
					$node->save();
					\Drupal::logger('events_edit_api')->info('Event updated successfully with ID ' . $node_id);
					return new JsonResponse([
						'status' => 'Success',
						'message' => 'Event updated successfully.',
					], 200);
				}
			}
		} catch (\Exception $exception) {
			return $this->exception_error_msg($exception->getMessage());
		}
	}

	/**
	 * Returns a JSON error response for an exception.
	 */
	private function exception_error_msg($message) {
		$this->logger->error($message);
		return new JsonResponse([
			'status' => 'Error',
			'message' => 'An unexpected error occurred.',
			'error' => $message,
		], 500);
	}
}
