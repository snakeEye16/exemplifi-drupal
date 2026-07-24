<?php

namespace Drupal\dept_workflow\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides an "Assigned Content" dashboard block.
 *
 * Shows content assigned to the current user based on their role:
 * - Author: Own content in Draft.
 * - Editor: Own Draft + Department content in Review.
 * - Approver: Department content in Reviewed.
 */
#[Block(
  id: "dept_workflow_assigned_content",
  admin_label: new TranslatableMarkup("Assigned Content"),
  category: new TranslatableMarkup("Department Workflow"),
)]
class AssignedContentBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Role-based permission mappings.
   */
  protected const ROLE_PERMISSIONS = [
    'approver' => 'use department_content transition reviewed_to_published',
    'editor' => 'use department_content transition review_to_reviewed',
  ];

  /**
   * Constructs a new AssignedContentBlock instance.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('logger.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account): AccessResult {
    return AccessResult::allowedIfHasPermission($account, 'view dept_workflow dashboard')
      ->addCacheContexts(['user.permissions']);
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    try {
      $user = $this->loadUserWithDepartment();
      
      if (!$user) {
        return $this->buildEmptyState(
          $this->t('Unable to load user profile. Please try again later.')
        );
      }

      $dept_tid = $this->getUserDepartmentId($user);
      
      // If user has no department, show message.
      if (!$dept_tid) {
        return $this->buildEmptyState(
          $this->t('Please set a department on your user profile to see assigned content.')
        );
      }

      // Load all landing page nodes with latest revisions.
      $nodes = $this->loadAllLandingPages();
      
      if (empty($nodes)) {
        return $this->buildEmptyState(
          $this->t('No content has been created yet.')
        );
      }

      // Filter nodes based on role.
      $filtered_nids = $this->filterNodesByRole($nodes, $user, $dept_tid);
      
      if (empty($filtered_nids)) {
        return $this->buildEmptyState(
          $this->t('Nothing currently assigned to you.')
        );
      }

      return $this->buildAssignedContentTable($filtered_nids);

    } catch (\Exception $e) {
      $this->loggerFactory->get('dept_workflow')
        ->error('Error building Assigned Content block: @message', [
          '@message' => $e->getMessage(),
          'trace' => $e->getTraceAsString(),
        ]);

      return $this->buildErrorState(
        $this->t('Unable to load assigned content. Please try again later.')
      );
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), ['user']);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return Cache::mergeTags(parent::getCacheTags(), [
      'node_list:landing_page',
      'node_list',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return Cache::PERMANENT;
  }

  /**
   * Loads the current user.
   *
   * @return \Drupal\user\UserInterface|null
   *   The user entity or NULL if not found.
   */
  protected function loadUserWithDepartment(): ?object {
    try {
      return $this->entityTypeManager
        ->getStorage('user')
        ->load($this->currentUser->id());
    } catch (\Exception $e) {
      $this->loggerFactory->get('dept_workflow')
        ->warning('Failed to load user: @message', [
          '@message' => $e->getMessage(),
        ]);
      return NULL;
    }
  }

  /**
   * Gets the user's department term ID.
   *
   * @param object $user
   *   The user entity.
   *
   * @return int|null
   *   The department term ID or NULL.
   */
  protected function getUserDepartmentId(object $user): ?int {
    if (!$user->hasField('field_department') || $user->get('field_department')->isEmpty()) {
      return NULL;
    }
    return (int) $user->get('field_department')->target_id;
  }

  /**
   * Loads all landing page nodes with their latest revisions.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Array of node entities with latest revisions.
   */
  protected function loadAllLandingPages(): array {
    $node_storage = $this->entityTypeManager->getStorage('node');
    
    try {
      // Get all node IDs.
      $nids = $node_storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'landing_page')
        ->execute();

      if (empty($nids)) {
        return [];
      }

      // Load the latest revision for each node.
      $nodes = [];
      foreach ($nids as $nid) {
        $latest_revision_id = $this->getLatestRevisionId($nid);
        if ($latest_revision_id) {
          $revision = $node_storage->loadRevision($latest_revision_id);
          if ($revision) {
            $nodes[$nid] = $revision;
          }
        }
      }

      return $nodes;

    } catch (\Exception $e) {
      $this->loggerFactory->get('dept_workflow')
        ->warning('Failed to load landing pages: @message', [
          '@message' => $e->getMessage(),
        ]);
      return [];
    }
  }

  /**
   * Gets the latest revision ID for a node.
   *
   * @param int $nid
   *   The node ID.
   *
   * @return int|null
   *   The latest revision ID or NULL.
   */
  protected function getLatestRevisionId(int $nid): ?int {
    $node_storage = $this->entityTypeManager->getStorage('node');
    
    try {
      $revision_ids = $node_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('nid', $nid)
        ->allRevisions()
        ->sort('vid', 'DESC')
        ->range(0, 1)
        ->execute();

      if (empty($revision_ids)) {
        return NULL;
      }

      return (int) key($revision_ids);

    } catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Filters nodes based on the user's role.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   Array of node entities.
   * @param object $user
   *   The user entity.
   * @param int|null $dept_tid
   *   The user's department term ID.
   *
   * @return array
   *   Array of filtered node IDs.
   */
  protected function filterNodesByRole(array $nodes, object $user, ?int $dept_tid): array {
    $account = $this->currentUser;

    // Approver: Department content in Reviewed state.
    if ($account->hasPermission(self::ROLE_PERMISSIONS['approver'])) {
      return $this->filterNodesByConditions($nodes, [
        'moderation_state' => 'reviewed',
        'field_department' => $dept_tid,
      ]);
    }

    // Editor: Own Draft + Department content in Review.
    if ($account->hasPermission(self::ROLE_PERMISSIONS['editor'])) {
      $own_drafts = $this->filterNodesByConditions($nodes, [
        'moderation_state' => 'draft',
        'uid' => $account->id(),
      ]);
      
      $in_review = $dept_tid ? $this->filterNodesByConditions($nodes, [
        'moderation_state' => 'review',
        'field_department' => $dept_tid,
      ]) : [];

      return array_unique(array_merge($own_drafts, $in_review));
    }

    // Author (default): Own content in Draft state.
    return $this->filterNodesByConditions($nodes, [
      'moderation_state' => 'draft',
      'uid' => $account->id(),
    ]);
  }

  /**
   * Filters nodes by conditions.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   Array of node entities.
   * @param array $conditions
   *   Associative array of field => value to match.
   *
   * @return array
   *   Array of matching node IDs.
   */
  protected function filterNodesByConditions(array $nodes, array $conditions): array {
    $filtered = [];

    foreach ($nodes as $node) {
      if ($this->nodeMatchesConditions($node, $conditions)) {
        $filtered[] = $node->id();
      }
    }

    return $filtered;
  }

  /**
   * Checks if a node matches all conditions.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   * @param array $conditions
   *   Associative array of field => value to match.
   *
   * @return bool
   *   TRUE if the node matches all conditions.
   */
  protected function nodeMatchesConditions(NodeInterface $node, array $conditions): bool {
    foreach ($conditions as $field => $value) {
      if ($value === NULL) {
        continue;
      }

      // Handle special fields.
      if ($field === 'uid') {
        if ((int) $node->getOwnerId() !== (int) $value) {
          return FALSE;
        }
        continue;
      }

      // Check if node has the field.
      if (!$node->hasField($field)) {
        return FALSE;
      }

      $field_value = $node->get($field);
      
      if ($field_value->isEmpty()) {
        return FALSE;
      }

      // Handle different field types.
      $field_type = $node->getFieldDefinition($field)->getType();
      
      if (in_array($field_type, ['entity_reference', 'taxonomy_term_reference'])) {
        if ((int) $field_value->target_id !== (int) $value) {
          return FALSE;
        }
      }
      else {
        if ($field_value->value !== $value) {
          return FALSE;
        }
      }
    }

    return TRUE;
  }

  /**
   * Builds the assigned content table.
   *
   * @param array $nids
   *   Array of node IDs.
   *
   * @return array
   *   Render array for the table.
   */
  protected function buildAssignedContentTable(array $nids): array {
    $node_storage = $this->entityTypeManager->getStorage('node');
    $nodes = $node_storage->loadMultiple($nids);
    
    $rows = [];
    foreach ($nodes as $node) {
      $rows[] = $this->buildTableRow($node);
    }

    // Sort rows by moderation state.
    usort($rows, function ($a, $b) {
      $state_order = ['draft' => 0, 'review' => 1, 'reviewed' => 2, 'published' => 3];
      $state_a = $a['#state'] ?? 'draft';
      $state_b = $b['#state'] ?? 'draft';
      return ($state_order[$state_a] ?? 0) - ($state_order[$state_b] ?? 0);
    });

    // Remove the internal state key.
    foreach ($rows as &$row) {
      unset($row['#state']);
    }

    return [
      '#theme' => 'table',
      '#header' => [
        $this->t('Title'),
        $this->t('State'),
        $this->t('Author'),
      ],
      '#rows' => $rows,
      '#attributes' => [
        'class' => ['dept-workflow-assigned-table'],
      ],
      '#cache' => [
        'contexts' => ['user'],
        'tags' => ['node_list:landing_page', 'node_list'],
      ],
    ];
  }

  /**
   * Builds a single table row.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return array
   *   Table row render array.
   */
  protected function buildTableRow(NodeInterface $node): array {
    $state = $node->hasField('moderation_state') 
      ? $node->get('moderation_state')->value 
      : '';
    
    $owner = $node->getOwner();
    $owner_name = $owner ? $owner->getDisplayName() : $this->t('Anonymous');

    return [
      'data' => [
        $node->toLink()->toString(),
        $this->t('@state', ['@state' => ucfirst($state)]),
        $owner_name,
      ],
      '#state' => $state,
      'class' => ['state-' . $state],
    ];
  }

  /**
   * Builds an empty state message.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The message to display.
   *
   * @return array
   *   Render array for empty state.
   */
  protected function buildEmptyState(TranslatableMarkup $message): array {
    return [
      '#markup' => $message,
      '#prefix' => '<div class="dept-workflow-empty-state">',
      '#suffix' => '</div>',
      '#cache' => [
        'contexts' => ['user'],
      ],
    ];
  }

  /**
   * Builds an error state message.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The error message to display.
   *
   * @return array
   *   Render array for error state.
   */
  protected function buildErrorState(TranslatableMarkup $message): array {
    return [
      '#markup' => $message,
      '#prefix' => '<div class="dept-workflow-error-state">',
      '#suffix' => '</div>',
      '#cache' => [
        'max-age' => 60,
      ],
    ];
  }

}