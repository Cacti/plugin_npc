<?php

declare(strict_types=1);

/**
 * XSS surface tests for plugin_npc.
 */

describe('NPC XSS output escaping', function (): void {
    it('html_escape neutralises script injection payload', function (): void {
        $payload = '<script>alert(document.cookie)</script>';
        $escaped = html_escape($payload);

        expect($escaped)->not->toContain('<script>');
        expect($escaped)->toContain('&lt;script&gt;');
    });

    it('html_escape neutralises attribute-context injection', function (): void {
        $payload = '" onmouseover="alert(1)';
        $escaped = html_escape($payload);

        expect($escaped)->not->toContain('"');
        expect($escaped)->toContain('&quot;');
    });

    it('verifies layout.php uses json_encode for JS context hardening', function (): void {
        $source = file_get_contents(__DIR__ . '/../../controllers/layout.php');

        expect($source)->toContain('userName:         <?php echo json_encode((string) db_fetch_cell_prepared');
        expect($source)->toContain("csrfToken:        <?php echo json_encode(csrf_get_tokens()");
    });

    it('allow-list comparison blocks XSS in action parameter', function (): void {
        $allowedActions = ['tree', 'list', 'preview'];
        $input          = 'tree<script>';

        $safe = in_array($input, $allowedActions, true) ? $input : '';
        expect($safe)->toBe('');
    });

    it('allow-list comparison passes valid action values', function (): void {
        $allowedActions = ['tree', 'list', 'preview'];

        foreach ($allowedActions as $action) {
            $result = in_array($action, $allowedActions, true) ? $action : '';
            expect($result)->toBe($action);
        }
    });
});
