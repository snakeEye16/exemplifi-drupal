<?php

namespace Drupal\dept_workflow;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Sends (or logs) the five workflow-transition notifications required by
 * the assignment: draft->review, review->draft (reject), review->reviewed,
 * reviewed->review (reject), reviewed->published.
 */
class NotificationService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected MailManagerInterface $mailManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected LoggerChannelInterface $logger,
  ) {}

  /**
   * Entry point called from dept_workflow_node_presave().
   */
  public function notifyTransition(NodeInterface $node, string $from, string $to): void {
    match (true) {
      $from === 'draft' && $to === 'review' => $this->notifyRoleUsers($node, 'editor',
        'Content ready for review: @title',
        'The Landing Page "@title" (@department) has been submitted for review.'),

      $from === 'review' && $to === 'draft' => $this->notifyUsers($node, [$node->getOwner()],
        'Your content was returned for revisions: @title',
        'Your Landing Page "@title" was rejected by the editor and returned to Draft for required changes.'),

      $from === 'review' && $to === 'reviewed' => $this->notifyRoleUsers($node, 'approver',
        'Content ready for approval: @title',
        'The Landing Page "@title" (@department) has been reviewed and is awaiting your final approval.'),

      $from === 'reviewed' && $to === 'review' => $this->notifyLastEditor($node,
        'Content sent back for further review: @title',
        'The Landing Page "@title" was rejected by the approver and returned to Review for further revisions.'),

      $from === 'reviewed' && $to === 'published' => $this->notifyDepartmentUsers($node,
        'Content published: @title',
        'The Landing Page "@title" has been published for the @department department.'),

      default => NULL,
    };
  }

  /**
   * Notify every user with a given role (e.g. all Editors, all Approvers).
   */
  protected function notifyRoleUsers(NodeInterface $node, string $role, string $subject, string $body): void {
    $storage = $this->entityTypeManager->getStorage('user');
    $ids = $storage->getQuery()
      ->condition('status', 1)
      ->condition('roles', $role)
      ->accessCheck(FALSE)
      ->execute();
    $this->notifyUsers($node, $storage->loadMultiple($ids), $subject, $body);
  }

  /**
   * Notify all users belonging to the node's department.
   */
  protected function notifyDepartmentUsers(NodeInterface $node, string $subject, string $body): void {
    $dept_tid = $node->hasField('field_department') && !$node->get('field_department')->isEmpty()
      ? $node->get('field_department')->target_id
      : NULL;
    if (!$dept_tid) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('user');
    $ids = $storage->getQuery()
      ->condition('status', 1)
      ->condition('field_department', $dept_tid)
      ->accessCheck(FALSE)
      ->execute();
    $this->notifyUsers($node, $storage->loadMultiple($ids), $subject, $body);
  }

  /**
   * Notify the specific editor who last approved this content into
   * Reviewed (tracked in field_last_editor), falling back to nobody if
   * that wasn't recorded (e.g. content moved through legacy data).
   */
  protected function notifyLastEditor(NodeInterface $node, string $subject, string $body): void {
    if (!$node->hasField('field_last_editor') || $node->get('field_last_editor')->isEmpty()) {
      return;
    }
    $editor = $this->entityTypeManager->getStorage('user')->load($node->get('field_last_editor')->target_id);
    $this->notifyUsers($node, $editor ? [$editor] : [], $subject, $body);
  }

  /**
   * Common send path: filters to users with the Content Notify checkbox
   * enabled, then emails (or logs, if SMTP isn't configured).
   *
   * @param \Drupal\user\UserInterface[] $users
   */
  protected function notifyUsers(NodeInterface $node, array $users, string $subject, string $body): void {
    $department_label = '';
    if ($node->hasField('field_department') && !$node->get('field_department')->isEmpty()) {
      $term = $node->get('field_department')->entity;
      $department_label = $term ? $term->label() : '';
    }

    $replacements = [
      '@title' => $node->label(),
      '@department' => $department_label,
    ];
    $subject = strtr($subject, $replacements);
    $body = strtr($body, $replacements);

    foreach ($users as $user) {
      if (!$user instanceof UserInterface || !$user->getEmail()) {
        continue;
      }
      // Respect the per-user Content Notify preference.
      if (!$user->hasField('field_content_notify') || empty($user->get('field_content_notify')->value)) {
        continue;
      }
      $this->deliver($user, $subject, $body, $node);
    }
  }

  /**
   * Sends via Drupal's mail system if SMTP is configured, otherwise logs
   * the notification detail through the Logger API as required by the
   * assignment.
   */
  protected function deliver(UserInterface $user, string $subject, string $body, NodeInterface $node): void {
    if ($this->smtpIsConfigured()) {
      $langcode = $user->getPreferredLangcode() ?: $this->languageManager->getDefaultLanguage()->getId();
      $result = $this->mailManager->mail(
        'dept_workflow',
        'workflow_transition',
        $user->getEmail(),
        $langcode,
        ['subject' => $subject, 'body' => $body],
        NULL,
        TRUE
      );
      if (!empty($result['result'])) {
        return;
      }
      // Mail send failed even though SMTP looked configured — fall
      // through to logging so the transition is never silently lost.
    }

    $this->logger->notice('Workflow notification (not emailed — SMTP not configured or send failed) for @uid on node @nid: @subject — @body', [
      '@uid' => $user->id(),
      '@nid' => $node->id(),
      '@subject' => $subject,
      '@body' => $body,
    ]);
  }

  /**
   * Best-effort detection of whether outgoing SMTP mail is configured.
   * Checks for the contrib SMTP module (smtp_on) and Symfony Mailer's
   * configured transport as the two common setups; otherwise assumes the
   * default PHP mail() backend, which most local/dev environments do not
   * have configured, and treats that as "not configured".
   */
  protected function smtpIsConfigured(): bool {
    if ($this->moduleHandler->moduleExists('smtp')) {
      return (bool) $this->configFactory->get('smtp.settings')->get('smtp_on');
    }
    if ($this->moduleHandler->moduleExists('symfony_mailer')) {
      $mailer_config = $this->configFactory->get('symfony_mailer.settings');
      return !empty($mailer_config->get('default_transport'));
    }
    return FALSE;
  }

}
