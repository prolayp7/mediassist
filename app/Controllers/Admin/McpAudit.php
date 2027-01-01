<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;

class McpAudit extends BaseController
{
    public function index(): string
    {
        return view('admin/mcp_audit/index', [
            'title' => 'MCP Audit | MediAssist',
        ]);
    }
}
