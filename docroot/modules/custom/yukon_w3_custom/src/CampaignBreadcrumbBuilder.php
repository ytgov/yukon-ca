<?php

namespace Drupal\yukon_w3_custom;

use Drupal\Core\Breadcrumb\Breadcrumb;
use Drupal\Core\Breadcrumb\BreadcrumbBuilderInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Link;
use Drupal\node\NodeInterface;

/**
 * Builds campaign page breadcrumbs from the campaign page hierarchy.
 *
 * The trail starts at the campaign home page (the page with no parent), not
 * at the Yukon.ca home page. The campaign home page itself gets no trail.
 */
class CampaignBreadcrumbBuilder implements BreadcrumbBuilderInterface {

  /**
   * Maximum number of ancestors to follow, in case of a parent loop.
   */
  const MAX_DEPTH = 10;

  /**
   * Constructs a CampaignBreadcrumbBuilder.
   *
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   The entity repository.
   */
  public function __construct(protected EntityRepositoryInterface $entityRepository) {}

  /**
   * {@inheritdoc}
   */
  public function applies(RouteMatchInterface $route_match) {
    $node = $route_match->getParameter('node');
    return $node instanceof NodeInterface && $node->bundle() === 'campaign_page';
  }

  /**
   * {@inheritdoc}
   */
  public function build(RouteMatchInterface $route_match) {
    $breadcrumb = new Breadcrumb();
    $breadcrumb->addCacheContexts(['route']);

    $node = $route_match->getParameter('node');
    $breadcrumb->addCacheableDependency($node);

    // The campaign home page (no parent) shows no breadcrumb.
    if ($node->get('field_parent_campaign_page')->isEmpty()) {
      return $breadcrumb;
    }

    // Collect ancestors, nearest first.
    $ancestors = [];
    $seen = [$node->id() => TRUE];
    $current = $node;
    while (count($ancestors) < self::MAX_DEPTH && ($parent = $current->get('field_parent_campaign_page')->entity)) {
      if (isset($seen[$parent->id()])) {
        break;
      }
      $seen[$parent->id()] = TRUE;
      $parent = $this->entityRepository->getTranslationFromContext($parent);
      $breadcrumb->addCacheableDependency($parent);
      $ancestors[] = $parent;
      $current = $parent;
    }

    $links = [];
    foreach (array_reverse($ancestors) as $ancestor) {
      $links[] = Link::fromTextAndUrl($ancestor->label(), $ancestor->toUrl());
    }
    $links[] = Link::createFromRoute($node->label(), '<none>');

    return $breadcrumb->setLinks($links);
  }

}
