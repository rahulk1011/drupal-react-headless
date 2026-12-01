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
 *   id = "eventdelete_rest",
 *   label = @Translation("Event Delete API"),
 *   uri_paths = {
 *     "create" = "/api/v1/delete-event",
 *   }
 * )
 */

class EventDelete extends ResourceBase {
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
			$container->get('logger.factory')->get('events_delete_api'),
			$container->get('current_user')
		);
	}

	/**
	 * Responds to DELETE Event requests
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
					$node->delete();
					\Drupal::logger('events_edit_api')->info('Event deleted successfully with ID ' . $node_id);
					return new JsonResponse([
						'status' => 'Success',
						'message' => 'Event deleted successfully.',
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
