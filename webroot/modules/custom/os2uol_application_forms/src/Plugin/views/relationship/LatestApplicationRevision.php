<?php

namespace Drupal\os2uol_application_forms\Plugin\views\relationship;

use Drupal\views\Attribute\ViewsRelationship;
use Drupal\views\Plugin\views\relationship\Standard;

/**
 * Joins the latest saved revision, including pending moderation revisions.
 */
#[ViewsRelationship('os2uol_latest_application_revision')]
class LatestApplicationRevision extends Standard {

  /**
   * {@inheritdoc}
   */
  public function query() {
    $this->ensureMyTable();
    $this->definition['left_formula'] = "(SELECT MAX(r.vid) FROM {node_revision} r WHERE r.nid = $this->tableAlias.nid)";
    parent::query();
  }

}
