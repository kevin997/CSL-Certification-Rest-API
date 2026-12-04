<?php

namespace App\Traits;

use App\Support\RichMetadata;

trait HasRichMetadata
{
    public function fill(array $attributes)
    {
        $plainBefore = [];
        foreach (['title', 'description'] as $field) {
            $plainBefore[$field] = $this->getAttributes()[$field] ?? null;
        }

        parent::fill($attributes);

        foreach ($plainBefore as $field => $previous) {
            $htmlField = $field.'_html';
            if (! array_key_exists($htmlField, $attributes) && array_key_exists($field, $attributes)
                && $previous !== ($this->getAttributes()[$field] ?? null) && $this->getAttribute($htmlField) !== null) {
                $this->setAttribute($htmlField, null);
            }
        }

        return $this;
    }

    public function setTitleHtmlAttribute($value): void
    {
        $this->attributes['title_html'] = RichMetadata::sanitize($value, true);
    }

    public function setDescriptionHtmlAttribute($value): void
    {
        $this->attributes['description_html'] = RichMetadata::sanitize($value, false);
    }
}
