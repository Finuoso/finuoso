<?php

namespace App\Mcp\Tools;

use RuntimeException;

/**
 * A call the tool will not answer, for a reason worth telling the model in
 * words. ReadTool::handle() turns it into an error result, as it does an
 * UnknownName; anything else thrown is a fault and stays one.
 */
final class ToolRefusal extends RuntimeException {}
