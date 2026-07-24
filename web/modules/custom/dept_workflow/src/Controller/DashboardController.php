<?php

namespace Drupal\dept_workflow\Controller;

use Drupal\Core\Controller\ControllerBase;

/**
 * Renders the two dashboard blocks on /dashboard.
 *
 * The blocks are also registered as normal Block plugins (see
 * src/Plugin/Block), so a site builder can alternatively place them in any
 * region/theme via Block Layout instead of using this route.
 */
class DashboardController extends ControllerBase {

  public function build() {
    $block_manager = \Drupal::service('plugin.manager.block');

    $build = [
      '#attributes' => ['class' => ['dept-workflow-dashboard']],
    ];

    foreach (['dept_workflow_content_summary', 'dept_workflow_assigned_content'] as $plugin_id) {
      $plugin = $block_manager->createInstance($plugin_id, []);
      $access = $plugin->access($this->currentUser(), TRUE);
      if ($access->isAllowed()) {
        $build[$plugin_id] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['dept-workflow-dashboard__block']],
          'label' => ['#markup' => '<h2>' . $plugin->label() . '</h2>'],
          'content' => $plugin->build(),
        ];
        $build[$plugin_id]['#cache']['contexts'] = $access->getCacheContexts();
      }
    }

    return $build;
  }

}
