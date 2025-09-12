<?php
declare(strict_types=1);

namespace Sbz\HypAtro\Listeners;

use Espo\Core\Hook\Hook;
use Espo\ORM\Entity;

/**
 * Mirrors classification behavior for Product Group:
 * - when a Product is related to a ProductGroup, the group's Attributes are attached
 *   to the Product with proper relationFields (panel, sortOrder) and inheritance flags;
 * - when unrelating, cleans up only attributes that came exclusively from that group;
 * - when attributes of a ProductGroup change, rebuilds inheritance for all linked products.
 */
class ProductGroupInheritance extends Hook
{
    /* -------------------- Product side -------------------- */

    public function afterRelate(Entity $entity, array $options): void
    {
        if ($entity->getEntityType() === 'Product' && ($options['link'] ?? null) === 'productGroups') {
            $this->attachGroupToProduct($entity, $options['foreign'] ?? null);
            return;
        }

        // Rebuild for all products if group->attributes changed
        if ($entity->getEntityType() === 'ProductGroup' && ($options['link'] ?? null) === 'attributes') {
            $this->onGroupAttributesChanged($entity);
        }
    }

    public function afterUnrelate(Entity $entity, array $options): void
    {
        if ($entity->getEntityType() === 'Product' && ($options['link'] ?? null) === 'productGroups') {
            $this->detachGroupFromProduct($entity, $options['foreign'] ?? null);
            return;
        }

        // Rebuild for all products if group->attributes changed
        if ($entity->getEntityType() === 'ProductGroup' && ($options['link'] ?? null) === 'attributes') {
            $this->onGroupAttributesChanged($entity);
        }
    }

    /* -------------------- Core logic -------------------- */

    private function attachGroupToProduct(Entity $product, ?Entity $group): void
    {
        if (!$group instanceof Entity) {
            return;
        }

        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        // Attributes of the group with relationFields (panel, sortOrder)
        $groupAttributes = $em->getRepository('Attribute')->findRelated($group, 'attributes');

        // Already linked to the product (avoid duplicates)
        $existingIds = $em->getRepository('Attribute')->findRelatedIds($product, 'attributes');

        foreach ($groupAttributes as $attr) {
            $attrId = $attr->id;

            $relationData = [
                'isInherited'     => true,
                'inheritedFrom'   => 'productGroup',
                'inheritedFromId' => $group->id,
                // take panel & sortOrder from ProductGroup->attributes link
                'panel'           => $attr->get('panel'),
                'sortOrder'       => $attr->get('sortOrder'),
            ];

            if (in_array($attrId, $existingIds, true)) {
                // attribute already linked to product — update inheritance labels & UI order/panel
                $rm->updateRelation($product, 'attributes', $attr, $relationData);
                continue;
            }

            // brand-new relation (behaves like classification)
            $rm->relate($product, 'attributes', $attr, $relationData);
        }
    }

    private function detachGroupFromProduct(Entity $product, ?Entity $group): void
    {
        if (!$group instanceof Entity) {
            return;
        }

        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        // Attributes linked to this group
        $attrIdsFromThisGroup = $em->getRepository('Attribute')->findRelatedIds($group, 'attributes');
        if (!$attrIdsFromThisGroup) {
            return;
        }

        // Attributes still coming from other sources (other groups / classifications)
        $keepIds = [];

        // other groups
        $otherGroups = $em->getRepository('ProductGroup')->findRelated($product, 'productGroups');
        foreach ($otherGroups as $g) {
            if ($g->id === $group->id) {
                continue;
            }
            $keepIds = array_merge(
                $keepIds,
                $em->getRepository('Attribute')->findRelatedIds($g, 'attributes')
            );
        }

        // classification (optional, if used in the project)
        if ($em->hasRepository('Classification')) {
            $classes = $em->getRepository('Classification')->findRelated($product, 'classifications');
            foreach ($classes as $c) {
                $keepIds = array_merge(
                    $keepIds,
                    $em->getRepository('Attribute')->findRelatedIds($c, 'attributes')
                );
            }
        }

        $keepIds = array_unique($keepIds);

        foreach ($attrIdsFromThisGroup as $attrId) {
            $attr = $em->getEntity('Attribute', $attrId);
            if (!$attr) {
                continue;
            }

            if (in_array($attrId, $keepIds, true)) {
                // there is another source — drop only our inheritance labels
                $rm->updateRelation($product, 'attributes', $attr, [
                    'isInherited'     => null,
                    'inheritedFrom'   => null,
                    'inheritedFromId' => null,
                ]);
                continue;
            }

            // no more sources — unlink completely
            $rm->unrelate($product, 'attributes', $attr);
        }
    }

    private function onGroupAttributesChanged(Entity $group): void
    {
        // When group's attribute set changes, rebuild inheritance for all its products
        $em = $this->getEntityManager();
        $products = $em->getRepository('Product')->findRelated($group, 'products');

        foreach ($products as $product) {
            // remove old trace from this group...
            $this->detachGroupFromProduct($product, $group);
            // ...and apply again (handles add/remove/move + panel/order changes)
            $this->attachGroupToProduct($product, $group);
        }
    }
}
