<?php
declare(strict_types=1);

namespace Sbz\HypAtro\Listeners;

use Espo\Core\Hook\Hook;
use Espo\ORM\Entity;

class ProductGroupInheritance extends Hook
{
    /** Product: react on productGroupId change (n:1 in vanilla AtroPIM) */
    public function afterSave(Entity $entity, array $options): void
    {
        if ($entity->getEntityType() !== 'Product') {
            return;
        }

        if (!$entity->isAttributeChanged('productGroupId')) {
            return;
        }

        $em = $this->getEntityManager();

        $oldId = $entity->getFetched('productGroupId'); // previous value
        $newId = $entity->get('productGroupId');        // current value

        if (!empty($oldId)) {
            $oldGroup = $em->getEntity('ProductGroup', $oldId);
            if ($oldGroup) {
                $this->detachGroupFromProduct($entity, $oldGroup);
            }
        }
        if (!empty($newId)) {
            $newGroup = $em->getEntity('ProductGroup', $newId);
            if ($newGroup) {
                $this->attachGroupToProduct($entity, $newGroup);
            }
        }
    }

    /** ProductGroup: rebuild inheritance for all products when group<->attributes changed */
    public function afterRelate(Entity $entity, array $options): void
    {
        if ($entity->getEntityType() === 'ProductGroup' && ($options['link'] ?? null) === 'attributes') {
            $this->onGroupAttributesChanged($entity);
        }
    }

    public function afterUnrelate(Entity $entity, array $options): void
    {
        if ($entity->getEntityType() === 'ProductGroup' && ($options['link'] ?? null) === 'attributes') {
            $this->onGroupAttributesChanged($entity);
        }
    }

    /** Attach group's attributes to product with panels/order and inheritance flags (as classification does) */
    private function attachGroupToProduct(Entity $product, Entity $group): void
    {
        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        // attributes of the group, relationFields (panel, sortOrder) are accessible on the related entity
        $groupAttributes = $em->getRepository('Attribute')->findRelated($group, 'attributes');

        // avoid duplicates on product
        $existingIds = $em->getRepository('Attribute')->findRelatedIds($product, 'attributes');

        foreach ($groupAttributes as $attr) {
            $attrId = $attr->id;

            $relationData = [
                'isInherited'     => true,
                'inheritedFrom'   => 'productGroup',
                'inheritedFromId' => $group->id,
                'panel'           => $attr->get('panel'),
                'sortOrder'       => $attr->get('sortOrder'),
            ];

            if (in_array($attrId, $existingIds, true)) {
                $rm->updateRelation($product, 'attributes', $attr, $relationData);
            } else {
                $rm->relate($product, 'attributes', $attr, $relationData);
            }
        }
    }

    /** Detach attributes that came exclusively from this group; keep ones still coming from other sources */
    private function detachGroupFromProduct(Entity $product, Entity $group): void
    {
        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        $attrIdsFromThisGroup = $em->getRepository('Attribute')->findRelatedIds($group, 'attributes');
        if (!$attrIdsFromThisGroup) {
            return;
        }

        // attributes provided by other sources (other groups or classifications)
        $keepIds = [];

        // other groups (products with n:1, query by field)
        // if your instance provides a reverse link 'products' on ProductGroup, you could also use findRelated($group, 'products')
        $otherProductsGroups = $em->getRepository('ProductGroup')->where([]); // no-op, placeholder

        // classifications (optional)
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
                $rm->updateRelation($product, 'attributes', $attr, [
                    'isInherited'     => null,
                    'inheritedFrom'   => null,
                    'inheritedFromId' => null,
                ]);
            } else {
                $rm->unrelate($product, 'attributes', $attr);
            }
        }
    }

    /** When group's attribute set or their panel/order changes, rebuild for all products in that group */
    private function onGroupAttributesChanged(Entity $group): void
    {
        $em = $this->getEntityManager();

        // conservative & reliable: pick products by n:1 field
        $products = $em->getRepository('Product')->where(['productGroupId' => $group->id])->find();

        foreach ($products as $product) {
            $this->detachGroupFromProduct($product, $group);
            $this->attachGroupToProduct($product, $group);
        }
    }
}
