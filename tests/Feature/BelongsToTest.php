<?php

namespace Makeable\LaravelTranslatable\Tests\Feature;

use Makeable\LaravelTranslatable\Scopes\ApplyLocaleScope;
use Makeable\LaravelTranslatable\Tests\Stubs\Comment;
use Makeable\LaravelTranslatable\Tests\Stubs\Post;
use Makeable\LaravelTranslatable\Tests\Stubs\PostMeta;
use Makeable\LaravelTranslatable\Tests\TestCase;
use Makeable\LaravelTranslatable\Translatable;

class BelongsToTest extends TestCase
{
    public function test_it_can_save_and_access_translated_belongs_to_relationships_from_translated_child()
    {
        $postMaster = factory(Post::class)
            ->with(1, 'english', 'translations')
            ->count(2)
            ->create()
            ->last(); // Ensure the post() relation on Meta doesn't just select the first post in table, but actually matches foreign key constraints

        $metaMaster = factory(PostMeta::class)->create();
        $metaTranslation = $metaMaster->getTranslationOrNew('en');

        $metaTranslation->post()->associate($postTranslation = $postMaster->getTranslation('en'))->save();

        $this->assertEquals($postMaster->id, $metaTranslation->post_id, 'It sets the master id');
        $this->assertEquals($postTranslation->id, $metaTranslation->post->id, 'When no locale set, it defaults to current locale of child');
        $this->assertEquals('en', $metaTranslation->post->locale, 'When no locale set, it defaults to current locale of child');

        $this->assertEquals(1, $metaTranslation->post()->count(), 'It always just matches 1 parent at a time');
        $this->assertEquals(1, $metaTranslation->post()->locale('da')->count());
        $this->assertEquals($postMaster->id, $metaTranslation->post()->locale('da')->first()->id, 'Another locale may be set on the relation which changes the outcome');
    }

    public function test_it_eager_loads_belongs_to_relations_when_some_foreign_keys_are_null()
    {
        $this->withoutDeprecationHandling();

        $post = factory(Post::class)->create();
        $metaWithPost = factory(PostMeta::class)->create(['post_id' => $post->id]);
        $metaWithoutPost = factory(PostMeta::class)->create(['post_id' => null]);

        $metas = PostMeta::with('post')->orderBy('id')->get()->keyBy('id');

        $this->assertEquals($post->id, $metas[$metaWithPost->id]->post->id);
        $this->assertNull($metas[$metaWithoutPost->id]->post);
    }

    public function test_it_can_load_nested_translatable_belongs_to_relations()
    {
        factory(Post::class)
            ->with(1, 'english', 'translations')
            ->andWith(1, 'swedish', 'translations')
            ->with(1, 'meta')
            ->with(1, 'english', 'meta.translations')
            ->count(2)
            ->create();

        $load = function ($locale) {
            return Post::latest()
                ->locale($locale)
                ->with('meta.post')
                ->first()
                ->toArray();
        };

        $result = $load('en');
        $this->assertEquals(1, count(data_get($result, 'meta')));
        $this->assertEquals('en', data_get($result, 'locale'));
        $this->assertEquals('en', data_get($result, 'meta.0.locale'));
        $this->assertEquals('en', data_get($result, 'meta.0.post.locale'));

        $result = $load('sv');
        $this->assertEquals(1, count(data_get($result, 'meta')));
        $this->assertEquals('sv', data_get($result, 'locale'));
        $this->assertEquals('da', data_get($result, 'meta.0.locale'), 'Fallback to master (da)');
        $this->assertEquals('sv', data_get($result, 'meta.0.post.locale'));
    }

    public function test_belongs_to_locale_scope_may_be_disabled()
    {
        $translation = factory(PostMeta::class)
            ->apply('english')
            ->with('master.post')
            ->with('english', 'master.post.translations')
            ->create();

        // Relation
        $this->assertEquals('en', $translation->post()->first()->locale);
        $this->assertEquals(1, $translation->post()->take(5)->count());
        $this->assertEquals('da', $translation->post()->withoutLocaleScope()->first()->locale);
        $this->assertEquals(1, $translation->post()->withoutLocaleScope()->take(5)->count());

        // Eager load
        $this->assertEquals('en', $translation->load('post')->post->locale);
        $this->assertEquals('da', $translation->load(['post' => function ($query) {
            $query->withoutLocaleScope();
        }])->post->locale);
    }

    public function test_regression_it_loads_the_default_locale_for_belongs_to_even_on_compatibility_mode()
    {
        $comment = factory(Comment::class)
            ->with(1, 'post')
            ->with('english', 'post.translations')
            ->create();

        Translatable::fetchAllLocalesByDefault();

        $this->assertEquals('da', $comment->post()->latest('id')->first()->locale);
        $this->assertEquals('da', $comment->load(['post' => function ($q) {
            $q->orderBy('id');
        }])->post->locale); // first result for eager-loads since no limit on this query

        Translatable::fetchMasterLocaleByDefault(); // reset
    }

    public function test_regression_it_respects_locale_and_global_locale_preferences_in_compatibility_mode()
    {
        $comment = factory(Comment::class)
        ->with(1, 'post')
        ->with('english', 'post.translations')
        ->create();

        Translatable::fetchAllLocalesByDefault();
        Post::setLocale('en');

        $this->assertEquals('en', $comment->post()->latest('id')->first()->locale);
        $this->assertEquals('en', $comment->load(['post' => function ($q) {
            $q->orderBy('id');
        }])->post->locale); // first result for eager-loads since no limit on this query

        Translatable::fetchMasterLocaleByDefault(); // reset
    }

    public function test_regression_it_always_fetches_the_exact_child_id_in_compatibility_mode()
    {
        factory(PostMeta::class)
            ->with(1, 'english', 'translations')
            ->with(1, 'english', 'post.translations')
            ->create();

        Translatable::fetchAllLocalesByDefault();

        // This issue occurs when eager loading parents onto their children, and parents are fetched in multiple languages.
        // When the bug exists, it would then fetch all parents in whatever language the first row was. Instead, the
        // correct behavior would be to only fetch the master version, which is what would normally happen without
        // this package installed.
        $meta = PostMeta::latest('id') // Trigger the issue by loading the english version first.
            ->get()
            ->load('post');

        $this->assertEquals('en', $meta->first()->locale);
        $this->assertEquals('da', $meta->first()->post->locale);
        $this->assertEquals('da', $meta->last()->locale);
        $this->assertEquals('da', $meta->last()->post->locale);

        Translatable::fetchMasterLocaleByDefault(); // reset
    }

    public function test_regression_it_respects_without_locale_scope_on_belongs_to_when_fetching_all_locales()
    {
        $master = factory(Post::class)->with(1, 'english', 'translations')->create();
        $translation = $master->getTranslation('en');

        ApplyLocaleScope::setMode(ApplyLocaleScope::FETCH_ALL_LOCALES_BY_DEFAULT);

        $comment = factory(Comment::class)->create(['post_id' => $translation->id]);

        $this->assertNull($comment->post); // Out of the box it won't find a post, as it expects the foreign key to point to the master post
        $this->assertEquals($translation->id, $comment->post()->withoutLocaleScope()->first()->id); // However we should be able to disable the local scope and just fetch the translated post

        // It works with eager load too
        $this->assertEquals($translation->id, $comment->unsetRelations()->load(['post' => function ($q) {
            return $q->withoutLocaleScope();
        }])->post->id);

        ApplyLocaleScope::setMode(ApplyLocaleScope::FETCH_MASTER_LOCALE_BY_DEFAULT);
    }
}
