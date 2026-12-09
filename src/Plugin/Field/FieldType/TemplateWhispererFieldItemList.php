<?php

namespace Drupal\template_whisperer\Plugin\Field\FieldType;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\template_whisperer\TemplateWhispererSuggestionUsage;

/**
 * Represents a list of Template Whisperer field items.
 */
class TemplateWhispererFieldItemList extends FieldItemList {

  /**
   * {@inheritdoc}
   *
   * The field items maintain the suggestions usage in their own postSave(),
   * which is never called once the field is emptied: the usage of the removed
   * suggestions is then released here.
   */
  public function postSave($update) {
    $result = parent::postSave($update);

    if (!$update || !$this->isEmpty()) {
      return $result;
    }

    $entity = $this->getEntity();
    $langcode = $this->getLangcode();
    // The original property is replaced by getOriginal() since Drupal 11.2.
    // @phpstan-ignore property.notFound, function.alreadyNarrowedType
    $original = method_exists($entity, 'getOriginal') ? $entity->getOriginal() : $entity->original;
    if (!$original || !$original->hasTranslation($langcode)) {
      return $result;
    }

    // The field stores the ID of the suggestion entity, which may differ from
    // its suggestion.
    $twSuggestionStorage = $this->getSuggestionStorage();
    $twSuggestionUsage = $this->getSuggestionUsage();

    foreach ($original->getTranslation($langcode)->get($this->getName()) as $item) {
      /** @var \Drupal\template_whisperer\Entity\TemplateWhispererSuggestionEntityInterface|null $suggestion */
      $suggestion = $item->target_id ? $twSuggestionStorage->load($item->target_id) : NULL;
      if ($suggestion) {
        $twSuggestionUsage->delete($suggestion, 'template_whisperer', $entity->getEntityTypeId(), $entity->id());
      }
    }

    return $result;
  }

  /**
   * Gets the Template Whisperer suggestion storage.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The suggestion storage.
   */
  protected function getSuggestionStorage(): EntityStorageInterface {
    return \Drupal::entityTypeManager()->getStorage('template_whisperer_suggestion');
  }

  /**
   * Gets the Template Whisperer suggestion usage service.
   *
   * @return \Drupal\template_whisperer\TemplateWhispererSuggestionUsage
   *   The suggestion usage service.
   */
  protected function getSuggestionUsage(): TemplateWhispererSuggestionUsage {
    return \Drupal::service('template_whisperer.suggestion.usage');
  }

}
