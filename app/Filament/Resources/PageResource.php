<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PageResource\Pages;
use App\Filament\Resources\PageResource\RelationManagers;
use App\Models\Page;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class PageResource extends Resource
{
    protected static ?string $model = Page::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.content');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.page.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.page.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('slug')->label(__('sanabel.page.slug'))->required(),
            Forms\Components\TextInput::make('title_ar')->label(__('sanabel.page.title'))->required(),
            Forms\Components\Textarea::make('body_ar')->label(__('sanabel.page.body'))->columnSpanFull(),
            Forms\Components\Toggle::make('is_published')->label(__('sanabel.page.is_published')),
            Forms\Components\TextInput::make('sort_order')->label(__('sanabel.page.sort_order'))->numeric()->minValue(0),

            /*
             | T-478 — «سنزودكم بالنصوص والبنرات اللازمة… مع وضع عبارة «قيد
             | التجهيز» للخدمات غير المفعلة تشغيلياً», 15 December: the banner,
             | the switch, and the button the switch takes off the page.
             */
            Forms\Components\Toggle::make('is_preparing')
                ->label(__('sanabel.page.is_preparing'))
                ->helperText(__('sanabel.page.is_preparing_help'))
                ->columnSpanFull(),
            Forms\Components\FileUpload::make('image')
                ->label(__('sanabel.page.image'))
                ->helperText(__('sanabel.page.image_help'))
                // T-413 — shrunk on the telephone before it is sent; see the macro.
                ->artwork()
                ->disk('public')
                ->directory('pages')
                ->columnSpanFull(),
            Forms\Components\TextInput::make('cta_label_ar')
                ->label(__('sanabel.page.cta_label'))
                ->helperText(__('sanabel.page.cta_label_help'))
                ->maxLength(255),
            Forms\Components\TextInput::make('cta_link')
                ->label(__('sanabel.page.cta_link'))
                ->maxLength(255)
                // The rule the bar's links follow (T-447): a path here or a
                // full address, never `javascript:`.
                ->rule('regex:/^(\/(?![\/\\\\\s])|https?:\/\/)/i')
                ->validationMessages(['regex' => __('sanabel.page.cta_link_invalid')]),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title_ar')->label(__('sanabel.page.title'))->searchable()->sortable(),
                Tables\Columns\IconColumn::make('is_published')->label(__('sanabel.page.is_published'))->boolean(),
                Tables\Columns\IconColumn::make('is_preparing')->label(__('sanabel.page.is_preparing'))->boolean(),
                Tables\Columns\TextColumn::make('sort_order')->label(__('sanabel.page.sort_order'))->numeric()->sortable(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                // T-113 — «إرسال رابط مباشر نقدر نختبره من الجوال»: the page
                // as a visitor sees it, one click from the row that edits it.
                Tables\Actions\Action::make('preview')
                    ->label(__('sanabel.page_section.preview'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Page $record) => url('/'.$record->slug))
                    ->openUrlInNewTab(),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100]);
    }

    public static function getRelations(): array
    {
        // T-113 — the page's sections, where the three levels are edited.
        return [RelationManagers\SectionsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPages::route('/'),
            'create' => Pages\CreatePage::route('/create'),
            'edit' => Pages\EditPage::route('/{record}/edit'),
        ];
    }
}
