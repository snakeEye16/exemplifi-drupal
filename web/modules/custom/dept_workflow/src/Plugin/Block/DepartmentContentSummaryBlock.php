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
use Drupal\content_moderation\ModerationInformationInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a "Department Content Summary" dashboard block.
 *
 * Shows a count of the current user's department Landing Page content,
 * grouped by moderation state (Draft / Review / Reviewed / Published).
 */
#[Block(
  id: "dept_workflow_content_summary",
  admin_label: new TranslatableMarkup("Department Content Summary"),
  category: new TranslatableMarkup("Department Workflow"),
)]
class DepartmentContentSummaryBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * The moderation states to display.
   */
  protected const MODERATION_STATES = [
    'draft' => 'Draft',
    'review' => 'Review',
    'reviewed' => 'Reviewed',
    'published' => 'Published',
  ];

  /**
   * Constructs a new DepartmentContentSummaryBlock instance.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected ModerationInformationInterface $moderationInformation,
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
      $container->get('content_moderation.moderation_information'),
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

      if (!$user || !$this->userHasDepartment($user)) {
        return $this->buildEmptyState(
          $this->t('Please set a department on your user profile to view the content summary.')
        );
      }

      $dept_tid = (int) $user->get('field_department')->target_id;
      $dept_label = $this->getDepartmentLabel($user);

      $nodes = $this->loadDepartmentNodes($dept_tid);
      $state_counts = $this->countNodesByState($nodes);
      $rows = $this->buildTableRows($state_counts);

      return $this->buildTable($rows, $dept_label);

    } catch (\Exception $e) {
      $this->loggerFactory->get('dept_workflow')
        ->error('Error building Department Content Summary block: @message', [
          '@message' => $e->getMessage(),
          'trace' => $e->getTraceAsString(),
        ]);

      return $this->buildErrorState(
        $this->t('Unable to load content summary. Please try again later.')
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
   * Loads the current user with their department field.
   */
  protected function loadUserWithDepartment(): ?object {
    try {
      return $this->entityTypeManager
        ->getStorage('user')
        ->load($this->currentUser->id());
    } catch (\Exception $e) {
      $this->loggerFactory->get('dept_workflow')
        ->warning('Failed to load user: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Checks if a user has a department field set.
   */
  protected function userHasDepartment(object $user): bool {
    return $user->hasField('field_department') &&
      !$user->get('field_department')->isEmpty();
  }

  /**
   * Gets the department label from the user.
   */
  protected function getDepartmentLabel(object $user): string {
    $term = $user->get('field_department')->entity;
    return $term ? $term->label() : '';
  }

  /**
   * Loads all landing page nodes for a department.
   */
  protected function loadDepartmentNodes(int $dept_tid): array {
    $node_storage = $this->entityTypeManager->getStorage('node');

    try {
      $nids = $node_storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', 'landing_page')
        ->condition('field_department', $dept_tid)
        ->execute();

      if (empty($nids)) {
        return [];
      }

      return $node_storage->loadMultiple($nids);

    } catch (\Exception $e) {
      $this->loggerFactory->get('dept_workflow')
        ->warning('Failed to load department nodes: @message', [
          '@message' => $e->getMessage(),
          'department_tid' => $dept_tid,
        ]);
      return [];
    }
  }

  /**
   * Counts nodes by moderation state using the latest revision.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   Array of node entities.
   *
   * @return array
   *   Associative array of state => count.
   */
  protected function countNodesByState(array $nodes): array {
    $counts = array_fill_keys(array_keys(self::MODERATION_STATES), 0);
    $node_storage = $this->entityTypeManager->getStorage('node');

    foreach ($nodes as $node) {
      try {
        // Get the latest revision ID for this node.
        // Node revisions use 'vid' as the revision ID field.
        $revision_ids = $node_storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('nid', $node->id())
          ->allRevisions()
          ->sort('vid', 'DESC')
          ->range(0, 1)
          ->execute();

        if (!empty($revision_ids)) {
          // The keys are revision IDs (vid).
          $revision_id = key($revision_ids);
          $latest_revision = $node_storage->loadRevision($revision_id);

          if ($latest_revision && $latest_revision->hasField('moderation_state')) {
            $state = $latest_revision->get('moderation_state')->value;
            if (isset($counts[$state])) {
              $counts[$state]++;
            }
          }
        }
      } catch (\Exception $e) {
        // Fallback: use the default revision if revision query fails.
        if ($node->hasField('moderation_state')) {
          $state = $node->get('moderation_state')->value;
          if (isset($counts[$state])) {
            $counts[$state]++;
          }
        }
        $this->loggerFactory->get('dept_workflow')
          ->warning('Failed to get latest revision for node @nid: @message', [
            '@nid' => $node->id(),
            '@message' => $e->getMessage(),
          ]);
      }
    }

    return $counts;
  }

  /**
   * Builds table rows from state counts.
   */
  protected function buildTableRows(array $counts): array {
    $rows = [];

    foreach (self::MODERATION_STATES as $state_id => $state_label) {
      $rows[] = [
        'data' => [
          $this->t('@label', ['@label' => $state_label]),
          $counts[$state_id] ?? 0,
        ],
        'class' => ['state-' . $state_id],
      ];
    }

    return $rows;
  }

  /**
   * Builds the table render array.
   */
  protected function buildTable(array $rows, string $department_label): array {
    return [
      '#theme' => 'table',
      '#header' => [
        $this->t('State'),
        $this->t('Count'),
      ],
      '#rows' => $rows,
      '#caption' => $this->t('@dept — Content by Workflow State', [
        '@dept' => $department_label,
      ]),
      '#attributes' => [
        'class' => ['dept-workflow-summary-table'],
      ],
      '#cache' => [
        'contexts' => ['user'],
        'tags' => ['node_list:landing_page', 'node_list'],
      ],
    ];
  }

  /**
   * Builds an empty state message.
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