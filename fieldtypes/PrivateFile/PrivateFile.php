<?php
namespace Birkly\FieldTypes\PrivateFile;

use Birkly\FieldTypes\BaseField;

class PrivateFile extends BaseField
{
    /** @var array<string, mixed> */
    protected $options = [];

    public function __construct(array $config)
    {
        parent::__construct($config);
        $this->options = is_array($config['options'] ?? null) ? $config['options'] : [];
    }

    public function getType(): string
    {
        return 'privatefile';
    }

    public function getCategory(): string
    {
        return 'Media';
    }

    public function getIcon(): string
    {
        return 'lock';
    }

    public function getDescription(): string
    {
        return 'A file from the private files library (not public media)';
    }

    public function isSensitive(): bool
    {
        return true;
    }

  /**
     * @param array<string, mixed> $fieldConfig
     */
    public function maskValueForApiRead($value, array $fieldConfig = [])
    {
        return '';
    }

    public function processValue($value)
    {
        $id = trim((string) $value);
        if ($id === '') {
            return '';
        }
        require_once __DIR__ . '/../../core/private_file_storage.php';

        return birkly_validate_private_file_id($id) ? $id : '';
    }

    /**
     * @param array<string, mixed> $fieldConfig
     * @param array<string, mixed> $context
     */
    public function formatValueForTemplate($value, array $fieldConfig = [], array $context = []): string
    {
        $collection = htmlspecialchars((string) ($context['collection'] ?? ''), ENT_QUOTES, 'UTF-8');
        $slug = htmlspecialchars((string) ($context['slug'] ?? ''), ENT_QUOTES, 'UTF-8');
        $name = htmlspecialchars((string) ($fieldConfig['name'] ?? ''), ENT_QUOTES, 'UTF-8');

        return '<a class="birkly-private-file" data-collection="' . $collection . '" data-slug="' . $slug
            . '" data-field="' . $name . '" hidden></a>';
    }

    public function render(): string
    {
        $name = htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8');
        $fileId = trim((string) ($this->value ?? ''));
        if (is_array($fileId)) {
            $fileId = '';
        }

        require_once __DIR__ . '/../../api/auth.php';
        require_once __DIR__ . '/../../core/private_file_storage.php';

        $canManage = isset($_SESSION['user']) && checkPermission($_SESSION['user'], 'manage_private_files');
        $label = 'Private file';
        $missing = false;
        if ($fileId !== '') {
            $meta = birkly_private_file_load_metadata();
            if (isset($meta[$fileId])) {
                $label = (string) ($meta[$fileId]['original_name'] ?? $label);
            } elseif (birkly_private_file_resolve_blob($fileId) === null) {
                $missing = true;
                $label = 'File missing';
            }
        }

        $warning = '';
        $entryId = (string) ($this->options['entry_id'] ?? '');
        $collection = (string) ($this->options['collection_slug'] ?? '');
        if ($fileId !== '' && $entryId !== '' && $collection !== '' && !$missing) {
            require_once __DIR__ . '/../../core/private_file_access.php';
            if (birkly_private_file_guest_access_allowed($fileId, $collection, $entryId, $this->name, null)) {
                $warning = '<p class="field-hint field-hint-warning">' . htmlspecialchars(
                    function_exists('birkly_admin_t')
                        ? birkly_admin_t('private_file_public_warning', 'This entry is public, so anyone who can open it can download this file.')
                        : 'This entry is public, so anyone who can open it can download this file.',
                    ENT_QUOTES,
                    'UTF-8'
                ) . '</p>';
            }
        }

        $idAttr = htmlspecialchars($fileId, ENT_QUOTES, 'UTF-8');
        if (!$canManage) {
            return '<div class="private-file-field private-file-field-readonly" id="field_' . $name . '">'
                . '<p class="private-file-readonly-label">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</p>'
                . '<input type="hidden" name="' . $name . '" value="' . $idAttr . '">'
                . '</div>';
        }

        $state = $fileId !== '' ? 'filled' : 'empty';
        $selectLabel = $fileId !== '' ? 'Replace' : 'Choose file';

        return '<div class="private-file-field file-field" id="field_' . $name . '" data-state="' . $state . '">'
            . $warning
            . '<p class="private-file-meta">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<div class="file-controls">'
            . '<button type="button" class="button is-small private-file-pick" data-field="' . $name . '">' . $selectLabel . '</button> '
            . '<button type="button" class="button is-small private-file-upload" data-field="' . $name . '">Upload</button> '
            . '<button type="button" class="button is-quiet is-small private-file-clear" data-field="' . $name . '"' . ($fileId === '' ? ' hidden' : '') . '>Clear</button>'
            . '</div>'
            . '<input type="file" id="private_file_input_' . $name . '" hidden>'
            . '<input type="hidden" name="' . $name . '" id="field_' . $name . '_value" value="' . $idAttr . '">'
            . '</div>';
    }

    public function validate($value): array
    {
        $errors = [];
        if ($this->required && trim((string) $value) === '') {
            $errors[] = $this->label . ' is required';
        }

        return $errors;
    }

    public function getJavaScript(): string
    {
        return (string) file_get_contents(__DIR__ . '/fieldtype.js');
    }

    public function getCSS(): string
    {
        return '.private-file-field-readonly .private-file-readonly-label{color:var(--text-2);}';
    }

    public function getAdminConfig(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'type' => 'privatefile',
            'required' => $this->required,
            'help' => $this->help,
            'group' => $this->group,
            'options' => $this->options,
        ];
    }

    public function getSchema(): array
    {
        return [
            'name' => $this->name,
            'type' => 'privatefile',
            'label' => $this->label,
            'required' => $this->required,
            'help' => $this->help,
            'group' => $this->group,
            'options' => $this->options,
        ];
    }

    public function getDefaultValue()
    {
        return '';
    }

    public function processLoadedValue($value)
    {
        return $value;
    }
}