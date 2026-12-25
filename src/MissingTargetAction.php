<?php
namespace Isekai\Patcher;

enum MissingTargetAction {
    case ERROR;
    case SKIP;
    case FORGET;
}
