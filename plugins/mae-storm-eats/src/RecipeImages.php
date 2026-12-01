<?php

declare(strict_types=1);

namespace MaeStorm\Eats;

final class RecipeImages
{
    public function useReviewPhoto(int $recipe_id, int $attachment_id): bool
    {
        if ($recipe_id <= 0 || $attachment_id <= 0 || has_post_thumbnail($recipe_id)) {
            return false;
        }

        return (bool) set_post_thumbnail($recipe_id, $attachment_id);
    }
}
