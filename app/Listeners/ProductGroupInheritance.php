<?php
declare(strict_types=1);

namespace Sbz\HypAtro\Listeners;

use Espo\Core\Hook\Hook;
use Espo\ORM\Entity;

class ProductGroupInheritance extends Hook
{
    /* -------------------- Product side -------------------- */

    public function afterRelate(Entity $entity, array $options): void
    {
        if ($entity->getEntityType() === 'Product' && ($options['link'] ?? null) === 'productGroups') {
            $this->attachGroupToProduct($entity, $options['foreign'] ?? null);
            return;
        }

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

        if ($entity->getEntityType() === 'ProductGroup' && ($options['link'] ?? null) === 'attributes') {
            $this->onGroupAttributesChanged($entity);
        }
    }

    /* -------------------- Core logic -------------------- */

    private function attachGroupToProduct(Entity $product, ?Entity $group): void
    {
        if (!$group instanceof Entity)
            return;

        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        // Group attributes with relationFields (panel, sortOrder)
        $groupAttributes = $em->getRepository('Attribute')->findRelated($group, 'attributes');

        // Already linked attributes for the product (to avoid duplication)
        $existingIds = $em->getRepository('Attribute')->findRelatedIds($product, 'attributes');

        foreach ($groupAttributes as $attr) {
            $attrId = $attr->id;
            if (in_array($attrId, $existingIds, true)) {
                // If there is already a record, mark it as inherited from the group (without breaking someone else's source)
                $rm->updateRelation($product, 'attributes', $attr, [
                    'isInherited' => true,
                    'inheritedFrom' => 'productGroup',
                    'inheritedFromId' => $group->id,
                    // Переносим панель и порядок из связи группы
                    'panel' => $attr->get('panel'),
                    'sortOrder' => $attr->get('sortOrder')
                ]);
                continue;
            }

            // Create a relationship like classification: with relationFields
            $rm->relate($product, 'attributes', $attr, [
                'isInherited' => true,
                'inheritedFrom' => 'productGroup',
                'inheritedFromId' => $group->id,
                'panel' => $attr->get('panel'),
                'sortOrder' => $attr->get('sortOrder')
            ]);
        }
    }

    private function detachGroupFromProduct(Entity $product, ?Entity $group): void
    {
        if (!$group instanceof Entity)
            return;

        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        // Attributes that came from this group
        $attrIdsFromThisGroup = $em->getRepository('Attribute')->findRelatedIds($group, 'attributes');
        if (!$attrIdsFromThisGroup)
            return;

        // Attributes that also come from other sources (other groups or classifications)
        $keepIds = [];

        // other groups
        $otherGroups = $em->getRepository('ProductGroup')->findRelated($product, 'productGroups');
        foreach ($otherGroups as $g) {
            if ($g->id === $group->id)
                continue;
            $keepIds = array_merge(
                $keepIds,
                $em->getRepository('Attribute')->findRelatedIds($g, 'attributes')
            );
        }

        // classification (if you use it)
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
            if (in_array($attrId, $keepIds, true)) {
                // there is another source - we just remove "our" trace:
                $attr = $em->getEntity('Attribute', $attrId);
                if ($attr) {
                    $rm->updateRelation($product, 'attributes', $attr, [
                        // reset only the labels of our source
                        'isInherited' => null,
                        'inheritedFrom' => null,
                        'inheritedFromId' => null
                    ]);
                }
                continue;
            }


            // there are no more sources - unlink completely
            $attr = $em->getEntity('Attribute', $attrId);
            if ($attr) {
                $rm->unrelate($product, 'attributes', $attr);
            }
        }
    }

    private function onGroupAttributesChanged(Entity $group): void
    {

        // when the list of attributes in a group has changed, we rebuild the inheritance for all its products
        $em = $this->getEntityManager();
        $products = $em->getRepository('Product')->findRelated($group, 'products'); // link name may differ
        foreach ($products as $product) {
            // First, we remove the trace from this group...
            $this->detachGroupFromProduct($product, $group);
            // ...and then reapply (in case of adding/moving panels/order)
            $this->attachGroupToProduct($product, $group);
        }
    }
}
