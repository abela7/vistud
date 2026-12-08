{{-- The one dialog of App\Livewire\Workspaces\Contents: a module, a folder, renaming a file, a web link, a module's instructions, uploading, a move, or deleting. --}}
@php
    $bulkCount = count($bulkKeys ?? []);
    $bulkWord = $bulkCount === 1 ? 'item' : 'items';
    $headings = [
        'file' => 'Rename file',
        'upload' => 'Upload files'.($target ? ' to '.$target : ''),
        'module' => $creating ? 'New module' : 'Edit module',
        'folder' => $creating ? 'New folder'.($target ? ' in '.$target : '') : 'Rename folder',
        'link' => $creating ? 'Add a link'.($target ? ' to '.$target : '') : 'Edit link',
        'instructions' => 'Instructions for '.$target,
        'move' => 'Move “'.$target.'”',
        'delete' => in_array($targetType, ['note', 'file'], true) ? 'Delete “'.$target.'” for good?' : 'Delete “'.$target.'”?',
        'bulk-move' => "Move {$bulkCount} {$bulkWord}",
        'bulk-delete' => "Delete {$bulkCount} {$bulkWord}?",
        'bulk-destroy' => "Delete {$bulkCount} {$bulkWord} forever?",
    ];
    $submit = [
        'module' => $creating ? 'Add module' : 'Save',
        'folder' => $creating ? 'Add folder' : 'Rename',
        'file' => 'Rename',
        'link' => $creating ? 'Add link' : 'Save',
        'instructions' => 'Save',
        'upload' => 'Upload',
        'move' => 'Move',
        'delete' => in_array($targetType, ['note', 'file'], true) ? 'Delete for good' : 'Delete',
        'bulk-move' => 'Move',
        'bulk-delete' => 'Delete',
        'bulk-destroy' => 'Delete forever',
    ];
@endphp
<dialog id="structure-dialog" class="modal" aria-labelledby="structure-dialog-title"
    wire:ignore.self
    x-data
    x-on:structure-dialog-open.window="$el.open || $el.showModal()"
    x-on:structure-dialog-close.window="$el.open && $el.close()"
    x-on:close="$wire.mode && $wire.close()"
    x-on:click="$event.target === $el && $el.close()">
    @if ($mode)
        <form wire:submit="save" novalidate class="modal-panel" wire:key="dialog-{{ $mode }}-{{ $targetId }}-{{ $creating ? 'new' : 'edit' }}">
            <div class="modal-head">
                <h2 id="structure-dialog-title" class="min-w-0 flex-1 text-lg font-semibold break-words" @if (in_array($mode, ['move', 'delete', 'bulk-move', 'bulk-delete', 'bulk-destroy'], true)) tabindex="-1" autofocus @endif>{{ $headings[$mode] ?? '' }}</h2>
                <button type="button" class="topbar-button -mt-1 -mr-2 shrink-0" aria-label="Close" x-on:click="$el.closest('dialog').close()">
                    <x-icon name="x" />
                </button>
            </div>

            <div class="space-y-4 px-5 pt-2">
                @if ($mode === 'module')
                    <x-field name="title" label="Title" wire:model="title" maxlength="120" autocomplete="off" hint="Like “Week 1: Cells”, “Chapter 3” or “Lab block”." autofocus />
                    <x-field name="moduleAbout" label="What it is about (optional)" wire:model="moduleAbout" maxlength="300" autocomplete="off" placeholder="Lab week: writing joins in SQL" hint="One line. The tutor reads it too." />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-field name="startsOn" label="Starts (optional)" type="date" wire:model="startsOn" />
                        <x-field name="endsOn" label="Ends (optional)" type="date" wire:model="endsOn" />
                    </div>
                @elseif ($mode === 'folder')
                    <x-field name="name" label="Name" wire:model="name" maxlength="120" autocomplete="off" autofocus />
                @elseif ($mode === 'file')
                    <x-field name="name" label="Name" wire:model="name" maxlength="200" autocomplete="off" hint="The ending (like .pdf) stays: it says what kind of file this is." autofocus />
                @elseif ($mode === 'link')
                    <x-field name="url" label="Address" type="url" inputmode="url" wire:model="url" maxlength="2000" autocomplete="off" placeholder="https://" autofocus />
                    <x-field name="name" label="Title (optional)" wire:model="name" maxlength="200" autocomplete="off" hint="Like “Joins explained (video)”. Left empty, it's the site's name." />
                @elseif ($mode === 'instructions')
                    <div class="field">
                        <label for="module-instructions" class="field-label">What should the assistant know when you study this module?</label>
                        <textarea id="module-instructions" class="input" rows="6" maxlength="2000" wire:model="instructions" autofocus aria-describedby="module-instructions-hint"></textarea>
                        <p id="module-instructions-hint" class="field-hint">Like “This week is revision: quiz me more than you explain” or “Focus on the SQL, skip the history”. It's added to the course's instructions when a study session starts.</p>
                        @error('instructions') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                @elseif ($mode === 'upload')
                    {{-- resources/js/uploader.js: each file on its own, a folder with its folders. Livewire leaves the list alone. --}}
                    <div class="space-y-3" wire:ignore
                        x-data="uploader({ url: @js(route('api.v1.files.store')), placeType: @js($targetType), placeId: @js($targetId), maxBytes: {{ $maxUpload }}, extensions: @js([...array_keys(\App\Study\FileTypes::TYPES), 'jpeg']) })">
                        <div class="drop-zone" x-bind:class="over && 'is-over'" x-on:dragover.prevent="over = true" x-on:dragleave="over = false" x-on:drop.prevent="drop($event)">
                            <x-icon name="upload" class="size-6 text-fg-muted" />
                            <span class="font-semibold only-fine-pointer">Drop files or folders here</span>
                            <span class="font-semibold only-touch">Choose files to upload</span>
                            <span class="text-sm text-fg-muted">PDF, Word, PowerPoint, Excel, OpenDocument, EPUB, text, code and images, up to {{ \Illuminate\Support\Number::fileSize($maxUpload) }} each.<span class="only-fine-pointer"> A folder keeps its folders.</span></span>
                            <div class="mt-2 flex flex-wrap justify-center gap-2">
                                <x-button icon="file-up" x-on:click="$refs.files.click()">Choose files</x-button>
                                <x-button icon="folder-input" class="only-fine-pointer" x-on:click="$refs.folder.click()">Choose a folder</x-button>
                            </div>
                            <input type="file" multiple hidden x-ref="files" x-on:change="choose($event)" accept="{{ \App\Study\FileTypes::accept() }}" data-upload-files>
                            <input type="file" hidden webkitdirectory x-ref="folder" x-on:change="choose($event)" data-upload-folder>
                        </div>
                        <p class="text-sm font-medium" role="status" x-text="summary"></p>
                        <ul class="upload-list" role="list" aria-label="Chosen files" x-show="items.length > 0" x-cloak>
                            <template x-for="item in items" x-bind:key="item.key">
                                <li class="upload-item" x-bind:data-state="item.state">
                                    <span class="upload-icon" aria-hidden="true">
                                        <span x-show="item.state === 'done'"><x-icon name="circle-check" class="size-4" /></span>
                                        <span x-show="item.state === 'refused'"><x-icon name="circle-alert" class="size-4" /></span>
                                        <span x-show="item.state === 'sending'"><x-icon name="loader-circle" class="size-4 animate-spin" /></span>
                                        <span x-show="item.state === 'waiting'"><x-icon name="file" class="size-4" /></span>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="upload-name" x-text="item.path"></span>
                                        <span class="upload-note" x-text="item.state === 'sending' ? `${item.progress}%` : item.note"></span>
                                        <span class="upload-progress" x-show="item.state === 'sending'"><span x-bind:style="`width: ${item.progress}%`"></span></span>
                                    </span>
                                </li>
                            </template>
                        </ul>
                    </div>
                @elseif (in_array($mode, ['move', 'bulk-move'], true))
                    <fieldset class="space-y-1">
                        <legend class="field-label mb-2">Move to</legend>
                        @foreach ($moveOptions as $option)
                            <label @class(['move-option', 'is-disabled' => $option['disabled']]) style="--depth: {{ $option['depth'] }}">
                                <input type="radio" name="destination" value="{{ $option['value'] }}" wire:model="destination" @disabled($option['disabled'])>
                                <x-icon :name="$option['icon']" class="size-4 shrink-0 text-fg-muted" />
                                <span class="min-w-0 break-words">{{ $option['label'] }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                @elseif ($mode === 'bulk-delete')
                    <p class="text-fg-muted">This can't be undone. Only empty folders and modules can be deleted.</p>
                @elseif ($mode === 'bulk-destroy')
                    <p class="text-fg-muted">The items will be permanently deleted from ViStud. This can't be undone.</p>
                @elseif ($targetType === 'note')
                    <p class="text-fg-muted">The note and every saved version of it are deleted. This can't be undone.</p>
                @elseif ($targetType === 'file')
                    <p class="text-fg-muted">The file is deleted from ViStud. This can't be undone.</p>
                @elseif ($targetType === 'link')
                    <p class="text-fg-muted">The link is removed from ViStud. The page it points to isn't touched.</p>
                @else
                    <p class="text-fg-muted">This can't be undone. Only an empty {{ $targetType }} can be deleted.</p>
                @endif

                @if ($error)
                    <x-alert tone="danger">{{ $error }}</x-alert>
                @endif
            </div>

            <div class="modal-actions">
                <x-button x-on:click="$el.closest('dialog').close()">{{ $mode === 'upload' ? 'Close' : 'Cancel' }}</x-button>
                @unless ($mode === 'upload')
                <x-button type="submit" :variant="in_array($mode, ['delete', 'bulk-delete', 'bulk-destroy'], true) ? 'danger' : 'primary'" wire:loading.attr="aria-busy" wire:target="save" :busy-label="in_array($mode, ['delete', 'bulk-delete', 'bulk-destroy'], true) ? 'Deleting…' : ($mode === 'upload' ? 'Checking…' : 'Saving…')">{{ $submit[$mode] ?? 'Save' }}</x-button>
                @endunless
            </div>
        </form>
    @endif
</dialog>
