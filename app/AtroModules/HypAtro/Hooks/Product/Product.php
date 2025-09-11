<?php
declare(strict_types=1);

namespace Sbz\HypAtro\Hooks\Product;

use Espo\ORM\Entity;
use Espo\Core\Hook\Hook;

class Product extends Hook
{
    public function afterRelate(Entity $product, array $options): void
    {
        if (($options['link'] ?? null) !== 'productGroups') {
            return;
        }
        $group = $options['foreign'] ?? null;     
        if (!$group instanceof Entity) {
            return;
        }
        $this->inheritGroupAttributes($product, $group);
    }

    public function afterUnrelate(Entity $product, array $options): void
    {
        if (($options['link'] ?? null) !== 'productGroups') {
            return;
        }
        $group = $options['foreign'] ?? null;
        if (!$group instanceof Entity) {
            return;
        }
        $this->removeInheritedGroupAttributes($product, $group);
    }

    protected function inheritGroupAttributes(Entity $product, Entity $group): void
    {
        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        $attrIds = $em->getRepository('Attribute')
            ->findRelatedIds($group, 'attributes');

        if (!$attrIds) return;

        $productAttrIds = $em->getRepository('Attribute')
            ->findRelatedIds($product, 'attributes');

        foreach ($attrIds as $attrId) {
            if (!in_array($attrId, $productAttrIds, true)) {
                $attr = $em->getEntity('Attribute', $attrId);
                if ($attr) {
                    $rm->relate($product, 'attributes', $attr);
                }
            }
        }
    }

    protected function removeInheritedGroupAttributes(Entity $product, Entity $group): void
    {
        $em = $this->getEntityManager();
        $rm = $this->getRelationManager();

        $attrIds = $em->getRepository('Attribute')
            ->findRelatedIds($group, 'attributes');

        if (!$attrIds) return;

        $groupsLeft = $em->getRepository('ProductGroup')->findRelated($product, 'productGroups');
        $keep = [];
        foreach ($groupsLeft as $g) {
            $keep = array_merge($keep, $em->getRepository('Attribute')->findRelatedIds($g, 'attributes'));
        }
        $keep = array_unique($keep);

        foreach ($attrIds as $attrId) {
            if (!in_array($attrId, $keep, true)) {
                $attr = $em->getEntity('Attribute', $attrId);
                if ($attr) {
                    $rm->unrelate($product, 'attributes', $attr);
                }
            }
        }
    }
}
