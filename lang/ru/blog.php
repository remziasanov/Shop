<?php

declare(strict_types=1);

/**
 * The blog (TZ section 39, BL): admin resources, storefront and RSS.
 */
return [

    'admin' => [
        'posts' => [
            'singular' => 'Статья',
            'plural' => 'Статьи',
        ],
        'rubrics' => [
            'singular' => 'Рубрика',
            'plural' => 'Рубрики',
        ],
        'tabs' => [
            'article' => 'Статья',
            'blocks' => 'Блоки',
            'publication' => 'Публикация',
            'seo' => 'SEO',
        ],
        'list_tabs' => [
            'all' => 'Все',
            'draft' => 'Черновики',
            'scheduled' => 'Запланированы',
            'published' => 'Опубликованы',
        ],
        'states' => [
            'draft' => 'Черновик',
            'scheduled' => 'Запланирована',
            'published' => 'Опубликована',
        ],
        'fields' => [
            'title' => 'Заголовок',
            'slug' => 'Адрес (slug)',
            'rubric' => 'Рубрика',
            'no_rubric' => 'Без рубрики',
            'excerpt' => 'Анонс',
            'cover_current' => 'Текущая обложка',
            'cover' => 'Обложка',
            'cover_remove' => 'Удалить обложку',
            'cover_alt' => 'Alt-текст обложки',
            'content' => 'Текст',
            'author' => 'Автор (как показать)',
            'created_by' => 'Создал',
            'status' => 'Состояние',
            'published_at' => 'Дата и время публикации',
            'related' => 'Читайте также',
            'meta_title' => 'Meta title',
            'meta_description' => 'Meta description',
            'noindex' => 'Не индексировать',
        ],
        'rubric_fields' => [
            'name' => 'Название',
            'slug' => 'Адрес (slug)',
            'description' => 'Описание',
            'is_active' => 'Активна',
            'posts' => 'Статей',
        ],
        'table' => [
            'cover' => 'Обложка',
            'title' => 'Заголовок',
            'rubric' => 'Рубрика',
            'state' => 'Состояние',
            'published_at' => 'Дата публикации',
            'updated_at' => 'Изменена',
        ],
        'actions' => [
            'open_on_site' => 'Открыть на сайте',
            'preview' => 'Предпросмотр',
            'publish' => 'Опубликовать',
            'unpublish' => 'Снять с публикации',
            'copy' => 'Создать копию',
            'delete_confirm' => 'Статья и её изображения будут удалены без возможности восстановления.',
        ],
        'notifications' => [
            'published' => 'Опубликовано: :count',
            'unpublished' => 'Снято с публикации: :count',
            'copied' => 'Копия создана',
        ],
        'copy_suffix' => ' (копия)',
    ],

    'errors' => [
        'forbidden' => 'Недостаточно прав для этого действия.',
        'delete_published' => 'Ничего не удалено: среди выбранных есть опубликованные или запланированные статьи, для их удаления нужно право «Блог: публикация».',
        'cover_missing' => 'Файл обложки не найден, загрузите его ещё раз.',
    ],

    'storefront' => [
        'all_rubrics' => 'Все',
        'rubrics_label' => 'Рубрики',
        'all_posts' => 'Все статьи',
        'related' => 'Читайте также',
        'draft_banner' => 'Черновик — виден только сотрудникам',
        'page_suffix' => ' — страница :page',
        'empty' => 'Статей пока нет.',
    ],

    'hints' => [
        'slug' => 'Оставьте пустым, чтобы построить из заголовка.',
        'excerpt' => 'Если пусто, берётся начало текста.',
        'new_cover' => 'JPEG, PNG или WebP до 10 МБ.',
        'author_name' => 'Имя сотрудника на сайт само не попадает. Пусто — берётся из настроек блога.',
        'status' => 'Публикация и смена даты требуют права «Блог: публикация».',
        'published_at' => 'Пусто — сейчас. Дата в будущем — статья выйдет сама.',
    ],
];
