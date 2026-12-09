<?php

namespace Drupal\template_whisperer\Plugin\Field\FieldType;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\template_whisperer\TemplateWhispererManager;
use Drupal\template_whisperer\TemplateWhispererSuggestionUsage;

/**
 * Plugin implementation of the 'template_whisperer' field type.
 */
#[FieldType(
  id: "template_whisperer",
  label: new TranslatableMarkup("Template Whisperer"),
  description: new TranslatableMarkup("This field stores a Template Whisperer entity reference."),
  default_widget: "template_whisperer",
  default_formatter: "template_whisperer",
  list_class: TemplateWhispererFieldItemList::class,
)]
class TemplateWhispererFieldItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function defaultFieldSettings() {
    return [
      'handler' => ['suggestions' => []],
    ] + parent::defaultFieldSettings();
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition) {
    return [
      'columns' => [
        'target_id' => [
          'type' => 'varchar',
          'length' => 128,
          'not null' => FALSE,
        ],
      ],
      'indexes' => [
        'target_id' => ['target_id'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition) {
    $properties = [];
    $properties['target_id'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Template Whisperer reference'))
      ->setRequired(TRUE);

    return $properties;
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty() {
    $target_id = $this->get('target_id')->getValue();
    return $target_id === NULL || $target_id === '';
  }

  /**
   * {@inheritdoc}
   */
  public function referencedEntities() {
    $referenced_entities = [];
    if (!$this->isEmpty()) {
      $entity = $this->getSuggestionStorage()->load($this->get('target_id')->getValue());

      if ($entity) {
        $referenced_entities[] = $entity;
      }
    }
    return $referenced_entities;
  }

  /**
   * {@inheritdoc}
   */
  public function fieldSettingsForm(array $form, FormStateInterface $form_state) {
    $element = [];

    /** @var \Drupal\Core\Entity\EntityFormInterface $form_object */
    $form_object = $form_state->getFormObject();
    /** @var \Drupal\field\FieldConfigInterface $field */
    $field = $form_object->getEntity();
    $settings = $this->getSettings();

    $whisperers = $this->getTemplateWhispererManager()->getList();

    $element['handler'] = [
      '#type'  => 'details',
      '#title' => $this->t('Reference type'),
      '#open'  => TRUE,
      '#description' => $this->t('These settings apply only to the @label field when used in the @bundle type.', [
        '@label'  => ucfirst($field->getLabel()),
        '@bundle' => ucfirst($field->getTargetBundle()),
      ]),
    ];

    $element['handler']['suggestions'] = [
      '#type'          => 'checkboxes',
      '#title'         => $this->t('Available Suggestions'),
      '#options'       => $whisperers,
      '#default_value' => $settings['handler']['suggestions'] ?? [],
      '#description'   => $this->t('The suggestion(s) that can be referenced through this field. Leave empty to allow all.'),
    ];

    return $element;
  }

  /**
   * {@inheritdoc}
   *
   * Use the PostSave process to populate suggestions usage.
   */
  public function postSave($update) {
    $entity = $this->getEntity();

    $twSuggestionUsage = $this->getSuggestionUsage();
    if (!$update) {
      // Add a new usage for newly changed suggestions.
      foreach ($this->referencedEntities() as $suggestion) {
        $twSuggestionUsage->add($suggestion, 'template_whisperer', $entity->getEntityTypeId(), $entity->id());
      }
    }
    else {
      // Get current target suggestion entities and suggestion IDs.
      $suggestions = $this->referencedEntities();
      $ids = [];

      /** @var \Drupal\template_whisperer\Entity\TemplateWhispererSuggestionEntityInterface $suggestion */
      foreach ($suggestions as $suggestion) {
        $ids[] = $suggestion->id();
      }

      // Get the suggestion IDs attached to the field before this update.
      $field_name = $this->getFieldDefinition()->getName();
      $original_ids = [];
      $langcode = $this->getLangcode();
      // The original property is replaced by getOriginal() since Drupal 11.2.
      // @phpstan-ignore property.notFound, function.alreadyNarrowedType
      $original = method_exists($entity, 'getOriginal') ? $entity->getOriginal() : $entity->original;
      if ($original && $original->hasTranslation($langcode)) {
        $original_items = $original->getTranslation($langcode)->{$field_name};
        foreach ($original_items as $item) {
          $original_ids[] = $item->target_id;
        }
      }

      // Decrement suggestion usage by 1 for suggestions that were
      // removed from the field.
      $removed_ids = array_filter(array_diff($original_ids, $ids));
      if (!empty($removed_ids)) {
        foreach ($removed_ids as $removed_id) {
          // The field stores the ID of the suggestion entity, which may
          // differ from its suggestion.
          /** @var \Drupal\template_whisperer\Entity\TemplateWhispererSuggestionEntityInterface|null $removed_suggestion */
          $removed_suggestion = $this->getSuggestionStorage()->load($removed_id);

          if ($removed_suggestion) {
            $twSuggestionUsage->delete($removed_suggestion, 'template_whisperer', $entity->getEntityTypeId(), $entity->id());
          }
        }
      }

      // Add new usage entries for newly added suggestions.
      foreach ($suggestions as $suggestion) {
        // Add new entry only if the suggestion has changed.
        if (!in_array($suggestion->id(), $original_ids)) {
          $twSuggestionUsage->add($suggestion, 'template_whisperer', $entity->getEntityTypeId(), $entity->id());
        }
      }
    }

    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function delete() {
    parent::delete();
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $this->getEntity();

    $twSuggestionUsage = $this->getSuggestionUsage();

    // If a translation is deleted only decrement the suggestion usage by one.
    // If the default translation is deleted remove all suggestion usages
    // within this entity.
    $count = $entity->isDefaultTranslation() ? 0 : 1;
    foreach ($this->referencedEntities() as $suggestion) {
      $twSuggestionUsage->delete($suggestion, 'template_whisperer', $entity->getEntityTypeId(), $entity->id(), $count);
    }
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

  /**
   * Gets the Template Whisperer manager.
   *
   * @return \Drupal\template_whisperer\TemplateWhispererManager
   *   The Template Whisperer manager.
   */
  protected function getTemplateWhispererManager(): TemplateWhispererManager {
    return \Drupal::service('plugin.manager.template_whisperer');
  }

}
