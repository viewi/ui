<?php

namespace Viewi\UI\Components\Tables;

use Viewi\Components\BaseComponent;
use Viewi\Components\DOM\DomEvent;
use Viewi\Components\DOM\DomHelper;
use Viewi\Components\DOM\HtmlNode;
use Viewi\DI\Inject;
use Viewi\DI\Scope;

class DataTable extends BaseComponent
{
    public ?string $id = null;
    public ?string $classList = null;
    public array $items = [];
    public array $columns = [];
    public bool $search = false;
    public bool $paging = false;
    public bool $add = false;
    public bool $remove = false;
    public bool $edit = false;
    public ?string $addLink = null;
    public ?string $addText = 'Add';
    public bool $editInline = false;
    /**
     * On a phone (< 576px) lay each row out as a card instead of a sideways-scrolling
     * table (`.table-stacked` in ui.css). Cells flow inline with their column title as
     * a label; mark the cells that carry the row's identity with `table-stacked-main`
     * to lift them to the top at full width. Column templates receive the title as
     * `label` so they can render it as `data-label` too.
     */
    public bool $stacked = false;
    public ?TableFilter $filter = null;
    /**
     * The table's root element, from which the checkboxes are reached. Typed ?HtmlNode on purpose:
     * an untyped property is not wired to its `#ref`, and stays null.
     */
    public ?HtmlNode $tableRoot = null;
    /** The sticky block above the rows; its height is what the column headers dock under. */
    public ?HtmlNode $tableHead = null;
    private bool $headWatched = false;
    public ?int $total = null;
    public ?int $pageSize = null;
    public $editItem = null;
    public bool $changeMode = false;
    /** Empty-state copy shown when there are no rows (see the 'empty' slot to override wholesale). */
    public string $emptyIcon = 'bi-inbox';
    public string $emptyTitle = 'Nothing here yet';
    public string $emptyText = '';
    /** Bound to the search box so "Clear search" can visibly reset it. */
    public string $searchValue = '';
    /**
     * Row selection for bulk actions: a checkbox per row, select-all in the header, and a bar over
     * the table (the `selection` slot) while anything is selected. Emits `selectionChange` with the
     * selected rows' keys.
     *
     * The selection is cleared whenever the rows change — another page, a new search, a different
     * filter — so an action can never apply to rows the person can no longer see.
     */
    public bool $selectable = false;
    /** What the selection bar says while nothing is selected; its space is kept either way. */
    public string $selectionHint = 'Select rows to act on several at once.';
    /**
     * What the selection bar says in place of "N selected"; '' = the count. For a page whose
     * selection reaches beyond the ticked rows ("All 1,240 matching selected").
     */
    public string $selectedText = '';
    /**
     * Rows can be dragged (onto a folder, say): `rowDragStart` carries the row's item, `rowDragEnd`
     * fires however the drag ends. What a drop means is the page's business.
     */
    public bool $draggableRows = false;
    /**
     * Rows per page to offer beside the pager; [] hides the choice. Emits `pageSize` with the
     * number, so the list can re-fetch (and remember it in the address).
     */
    public array $pageSizes = [10, 25, 50, 100];
    /**
     * Keep the column headers (and the selection bar, when rows can be selected) in view while the
     * table is scrolled - worth it once a page holds 50 or 100 rows. Opt-in: a table inside a
     * scrolling panel or a modal has nothing to stick to.
     */
    public bool $sticky = false;
    /** The property that identifies a row for selection. */
    public string $selectKey = 'Id';
    /**
     * Optional fn($item): bool. A row it returns false for shows no edit or delete button, for
     * rows the page lists but nobody may change (a workspace's owner). Null shows them on every row.
     */
    public $rowActions = null;
    /**
     * Keys of the selected rows. Always replaced, never mutated in place: an array written into is
     * not reactive, so the checkboxes would not follow.
     */
    public array $selectedKeys = [];
    public bool $allSelected = false;
    public bool $someSelected = false;
    public int $selectedCount = 0;

    /** The selection bar's count: selectedText when the page set one, else "N selected". */
    public function selectedLabel(): string
    {
        return $this->selectedText !== '' ? $this->selectedText : $this->selectedCount . ' selected';
    }

    /**
     * "No rows" has two very different causes and must not share one message: the
     * list is genuinely empty (offer the create action), or the current search
     * filtered everything out (offer to clear it — offering "Add" there is wrong).
     */
    /**
     * The pager row only when it can do something: more rows than the smallest page size holds.
     * Four members under "Showing 1 to 4 of 4", a size picker and one page button was noise.
     */
    public function showsPager(): bool
    {
        if ($this->filter === null || $this->filter->paging === null) {
            return true;
        }
        $smallest = $this->filter->paging->size;
        foreach ($this->pageSizes as $size) {
            if ($size < $smallest) {
                $smallest = $size;
            }
        }
        return $this->filter->paging->total > $smallest;
    }

    /** Whether this row gets the edit and delete buttons (see $rowActions). */
    public function hasActions($item): bool
    {
        return $this->rowActions === null || ($this->rowActions)($item);
    }

    public function isFiltered(): bool
    {
        return $this->filter !== null && $this->filter->searchText !== '';
    }

    public function clearSearch()
    {
        $this->searchValue = '';
        $this->onSearch('');
    }

    public function __construct(
        #[Inject(Scope::PARENT)]
        private ?DataTableContext $tableContext
    ) {}

    public function init()
    {
        if ($this->tableContext !== null) {
            $this->tableContext->onUpdate(function (array $props) {
                // TODO: make Viewi feature, pass props though context
                // searchValue: a list restoring its search from the URL has to show it in the box, or
                // the rows are filtered by a term the person cannot see.
                $names = ['id', 'classList', 'items', 'columns', 'search', 'searchValue', 'paging', 'add', 'remove', 'edit', 'filter', 'addText', 'editInline', 'editItem', 'changeMode'];
                foreach ($names as $name) {
                    if (isset($props[$name])) {
                        $this->{$name} = $props[$name];
                    }
                }
                if (isset($props['items'])) {
                    // New rows (another page, a new search): drop the selection with them.
                    $this->clearSelection();
                }
            });
        }
    }

    public function isSelected($item): bool
    {
        return in_array($item->{$this->selectKey}, $this->selectedKeys, true);
    }

    public function toggleRow($item)
    {
        $key = $item->{$this->selectKey};
        if (in_array($key, $this->selectedKeys, true)) {
            $this->setSelection(array_values(array_filter($this->selectedKeys, fn($k) => $k !== $key)));
            return;
        }
        $this->setSelection([...$this->selectedKeys, $key]);
    }

    /** The header checkbox: select every row on the page, or — when all already are — none. */
    public function toggleAll()
    {
        if ($this->allSelected) {
            $this->setSelection([]);
            return;
        }
        $keys = [];
        foreach ($this->items as $item) {
            $keys[] = $item->{$this->selectKey};
        }
        $this->setSelection($keys);
    }

    public function clearSelection()
    {
        if (count($this->selectedKeys) > 0) {
            $this->setSelection([]);
        }
    }

    private function setSelection(array $keys)
    {
        $this->selectedKeys = $keys;
        $this->selectedCount = count($keys);
        $this->allSelected = count($this->items) > 0 && $this->selectedCount === count($this->items);
        $this->someSelected = $this->selectedCount > 0 && !$this->allSelected;
        // Set the checkboxes' DOM PROPERTIES, not only the bound `checked` attribute: once a person
        // has clicked a checkbox it stops following the attribute, so "select none" after ticking
        // two rows by hand left those two ticked. The header's half-checked state has no attribute
        // at all.
        // $tableRoot is null on the server, so this only ever runs in the browser.
        if ($this->tableRoot !== null) {
            // The header's select-all, and its twin in the selection bar for stacked cards (which
            // hide the header).
            $heads = DomHelper::getDomList($this->tableRoot->querySelectorAll('thead th.table-select input, .data-table-select-all'));
            $headCount = count($heads);
            for ($h = 0; $h < $headCount; $h++) {
                $heads[$h]->checked = $this->allSelected;
                $heads[$h]->indeterminate = $this->someSelected;
            }
            $boxes = DomHelper::getDomList($this->tableRoot->querySelectorAll('tbody td.table-select input'));
            $size = count($boxes);
            $rows = count($this->items);
            for ($i = 0; $i < $size; $i++) {
                $boxes[$i]->checked = $i < $rows
                    && in_array($this->items[$i]->{$this->selectKey}, $this->selectedKeys, true);
            }
        }
        $this->emitEvent('selectionChange', $keys);
    }

    public function onRowDragStart($item, DomEvent $event)
    {
        if (!$this->draggableRows) {
            return;
        }
        // Firefox starts no drag without data; the row's key is what a drop target would want.
        if ($event->dataTransfer !== null) {
            $event->dataTransfer->setData('text/plain', '' . $item->{$this->selectKey});
            $event->dataTransfer->effectAllowed = 'move';
        }
        $this->emitEvent('rowDragStart', $item);
    }

    /**
     * Refs are assigned while the template renders, which is AFTER mounted(), so the measurement
     * starts here - once, on the first render.
     */
    public function rendered()
    {
        if (!$this->headWatched) {
            $this->headWatched = true;
            $this->watchHeadHeight();
        }
    }

    /**
     * Keep --data-table-head-h equal to the sticky block's height, so the column headers dock right
     * under it however it grows (the selection bar filling, a breadcrumb wrapping, a narrower
     * window). A ResizeObserver, because no PHP-side hook sees a layout change; it costs nothing
     * while nothing moves, and the server never runs it.
     */
    private function watchHeadHeight()
    {
        <<<'javascript'
        const head = $this.tableHead, root = $this.tableRoot;
        if (!head || !root || typeof ResizeObserver === 'undefined') {
            return;
        }
        const apply = () => root.style.setProperty('--data-table-head-h', head.offsetHeight + 'px');
        apply();
        new ResizeObserver(apply).observe(head);
        javascript;
    }

    public function onPageSize(DomEvent $event)
    {
        $size = (int) $event->target->value;
        if ($size > 0) {
            $this->emitEvent('pageSize', $size);
            $this->tableContext?->emitEvent('pageSize', $size);
        }
    }

    public function onRowDragEnd()
    {
        if ($this->draggableRows) {
            $this->emitEvent('rowDragEnd', true);
        }
    }

    public function mounted()
    {
        if ($this->filter === null) {
            // Locals first: the transpiler drops the ?? inside a unary plus (`+ ($x ?? 10)` becomes
            // `+$x`), which built a filter with page size 0 when no pageSize was passed.
            $size = $this->pageSize ?? 10;
            $total = $this->total ?? count($this->items);
            $this->filter = new TableFilter((int) $size);
            $this->filter->paging->setTotal((int) $total);
        }
    }

    public function finishEdit()
    {
        $this->changeMode = false;
        $this->editItem = null;
    }

    public function onSearch(string $content)
    {
        $this->filter->searchText = $content;
        $this->filter->paging->page = 1;
        $this->emitEvent('search', $this->filter->searchText);
        $this->tableContext?->emitEvent('search', $this->filter->searchText);
    }

    public function onDelete($item)
    {
        $this->emitEvent('delete', $item);
        $this->tableContext?->emitEvent('delete', $item);
    }

    public function onEdit($item)
    {
        if ($this->editInline) {
            $this->editItem = $item;
            $this->changeMode = true;
        }
        $this->emitEvent('edit', $item);
        $this->tableContext?->emitEvent('edit', $item);
    }

    public function onCreate()
    {
        $this->emitEvent('create');
        $this->tableContext?->emitEvent('create');
    }

    public function onSave($item)
    {
        $this->emitEvent('save', $item);
        $this->tableContext?->emitEvent('save', $item);
    }

    public function onCancel()
    {
        $editedItem = $this->editItem;
        $this->editItem = null;
        $this->changeMode = false;
        $this->emitEvent('cancel', $editedItem);
        $this->tableContext?->emitEvent('cancel', $editedItem);
    }

    public function onPageChange()
    {
        $this->emitEvent('page', $this->filter->paging);
        $this->tableContext?->emitEvent('page', $this->filter->paging);
    }
}
