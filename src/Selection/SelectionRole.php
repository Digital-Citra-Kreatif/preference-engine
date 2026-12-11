<?php

declare(strict_types=1);

namespace TasteLab\PreferenceEngine\Selection;

enum SelectionRole: string
{
    case Learn = 'learn';
    case Confirm = 'confirm';
    case Explore = 'explore';
}
