<?php

namespace Viewi\UI\Components\Modals;

class ModalModel
{
    public bool $show = true;
    public ?string $id = null;

    /**
     * @param string $confirmText the confirm button: the action's verb ("Delete link"), not "Confirm"
     * @param string $confirmClass btn-danger for destructive actions, btn-primary for the rest
     */
    public function __construct(
        public string $title,
        public $onConfirm = null,
        public $onCancel = null,
        public string $confirmText = 'Confirm',
        public string $confirmClass = 'btn-danger'
    ) {}
}
