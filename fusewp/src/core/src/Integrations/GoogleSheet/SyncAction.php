<?php

namespace FuseWP\Core\Integrations\GoogleSheet;

use FuseWP\Core\Admin\Fields\FieldMap;
use FuseWP\Core\Admin\Fields\Select;
use FuseWP\Core\Integrations\AbstractSyncAction;
use FuseWP\Core\Sync\Sources\MappingUserDataEntity;

class SyncAction extends AbstractSyncAction
{
    protected $googleSheetInstance;

    /**
     * @param GoogleSheet $googleSheetInstance
     */
    public function __construct($googleSheetInstance)
    {
        $this->googleSheetInstance = $googleSheetInstance;
    }

    /**
     * @return mixed
     */
    public function get_integration_id()
    {
        return $this->googleSheetInstance->id;
    }

    /**
     * @param $index
     *
     * @return mixed
     */
    public function get_fields($index)
    {
        $prefix = $this->get_field_name($index);

        return [
            (new Select($prefix(self::EMAIL_LIST_FIELD_ID), esc_html__('Select Spreadsheet File', 'fusewp')))
                ->set_db_field_id(self::EMAIL_LIST_FIELD_ID)
                ->set_classes(['fusewp-sync-list-select'])
                ->set_options($this->googleSheetInstance->get_email_list())
                ->set_required()
                ->set_placeholder('&mdash;&mdash;&mdash;')
        ];
    }

    /**
     * The sheet a sync writes to: the one chosen,
     * else the spreadsheet's first, as the field mapping shows.
     */
    protected function sheet_name($list_id)
    {
        $sheet = (string)($GLOBALS['fusewp_sync_destination'][$list_id]['gsheet_file_sheets'] ?? '');

        if ('' === $sheet) $sheet = (string)current((array)$this->googleSheetInstance->get_spreadsheet_sheets($list_id));

        return '' === $sheet ? 'false' : $sheet;
    }

    public function get_list_fields($list_id = '', $index = '')
    {
        $prefix = $this->get_field_name($index);

        $fields[] = (new Select($prefix('gsheet_file_sheets'), esc_html__('Select Sheet', 'fusewp')))
            ->set_db_field_id('gsheet_file_sheets')
            ->set_options($this->googleSheetInstance->get_spreadsheet_sheets($list_id))
            ->set_required()
            ->set_placeholder('&mdash;&mdash;&mdash;');

        $fields[] = (new FieldMap($prefix(self::CUSTOM_FIELDS_FIELD_ID), esc_html__('Map Custom Fields', 'fusewp')))
            ->set_db_field_id(self::CUSTOM_FIELDS_FIELD_ID)
            ->set_integration_name($this->googleSheetInstance->title)
            ->set_integration_contact_fields($this->googleSheetInstance->get_contact_fields($list_id))
            ->set_mappable_data($this->get_mappable_data());

        return $fields;
    }

    public function get_list_fields_default_data()
    {
        return [
            'custom_fields' => [
                'mappable_data'       => [
                    'first_name',
                    'last_name',
                ],
                'mappable_data_types' => [
                    'text',
                    'text',
                ],
                'field_values'        => [
                    '',
                    '',
                ]
            ]
        ];
    }

    protected function transform_custom_field_data($custom_fields, MappingUserDataEntity $mappingUserDataEntity)
    {
        $output = [];

        if (is_array($custom_fields) && ! empty($custom_fields)) {

            $mappable_data       = fusewpVar($custom_fields, 'mappable_data', []);
            $mappable_data_types = fusewpVar($custom_fields, 'mappable_data_types', []);
            $field_values        = fusewpVar($custom_fields, 'field_values', []);

            if (is_array($field_values) && ! empty($field_values)) {

                foreach ($field_values as $index => $field_value) {

                    if ( ! empty($mappable_data[$index])) {

                        $data = $mappingUserDataEntity->get($mappable_data[$index]);

                        if (fusewp_is_valid_data($data)) {
                            $output[$field_value] = $data;
                        }
                    }
                }
            }
        }

        return $output;
    }

    /**
     * Values are sent with USER_ENTERED so numbers and dates keep their type, which also makes
     * Sheets evaluate a value that starts like a formula. Synced values are typed by site visitors,
     * so such a value is stored as text instead (a leading apostrophe, which Sheets doesn't display).
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function neutralize_formula($value)
    {
        if ( ! is_string($value) || $value === '' || is_numeric($value)) return $value;

        if (in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'" . $value;
        }

        return apply_filters('fusewp_google_sheet_neutralize_formula', $value);
    }

    /**
     * @param $list_id
     * @param $email_address
     * @param $mappingUserDataEntity
     * @param $custom_fields
     * @param $tags
     * @param $old_email_address
     *
     * @return bool
     */
    public function subscribe_user($list_id, $email_address, $mappingUserDataEntity, $custom_fields = [], $tags = '', $old_email_address = '')
    {
        $func_args = $this->get_sync_payload_json_args(func_get_args());

        $sheet_name = $this->sheet_name($list_id);

        try {

            $headers = $this->googleSheetInstance->get_sheet_header_columns($list_id, $sheet_name);

            $custom_data = $this->transform_custom_field_data($custom_fields, $mappingUserDataEntity);

            $valueArray = [];

            // one column past the last header, as before ('A' incremented once per header).
            $lastHeaderColumnAlphabetKey = self::column_letter(count($headers) + 1);

            foreach ($headers as $header) {

                $data = '';

                if ( ! empty($custom_data[$header])) {
                    $data .= $custom_data[$header];
                }

                $valueArray[] = self::neutralize_formula($data);
            }

            $properties = apply_filters(
                'fusewp_google_sheet_subscription_parameters',
                ['values' => [$valueArray]],
                $this
            );

            // we don't do anything if email is changed/updated.

            $response = $this->googleSheetInstance->apiClass()->apiRequest(
                sprintf('%s/values/%s!A:%s:append?valueInputOption=USER_ENTERED',
                    rawurlencode($list_id),
                    rawurlencode($sheet_name),
                    $lastHeaderColumnAlphabetKey
                ),
                'POST',
                $properties,
                ['Content-Type' => 'application/json']
            );

            return isset($response->spreadsheetId);

        } catch (\Exception $e) {

            fusewp_log_error($this->googleSheetInstance->id, __METHOD__ . ':' . $e->getMessage() . '|' . $func_args);

            return false;
        }
    }

    /**
     * @param $list_id
     * @param $email_address
     *
     * @return bool
     */
    public function unsubscribe_user($list_id, $email_address)
    {
        $func_args = $this->get_sync_payload_json_args(func_get_args());

        $sheet_name = $this->sheet_name($list_id);

        try {
            // Find email in the spreadsheet: false is a failed lookup, [] is "not in the sheet".
            $email_datas = $this->find_email_in_spreadsheet($list_id, $email_address, $sheet_name);

            if (false === $email_datas) {
                fusewp_log_error($this->googleSheetInstance->id, __METHOD__ . ': couldn\'t read the sheet (no Email column, or the API failed)|' . $func_args);

                return false;
            }

            if (empty($email_datas)) return fusewp_nothing_to_remove();

            if (is_array($email_datas)) {

                foreach ($email_datas as $email_data) {

                    $row_index  = $email_data['row_index'];
                    $headers    = $email_data['headers'];
                    $sheet_name = $email_data['sheet_name'];

                    // Determine the last column letter
                    $last_column = self::column_letter(count($headers));

                    // Clear the row data
                    $empty_row = array_fill(0, count($headers), "");

                    $clear_properties = [
                        'values' => [$empty_row]
                    ];

                    $this->googleSheetInstance->apiClass()->apiRequest(
                        sprintf('%s/values/%s!A%d:%s%d?valueInputOption=USER_ENTERED', rawurlencode($list_id), rawurlencode($sheet_name), $row_index, $last_column, $row_index),
                        'PUT',
                        $clear_properties,
                        ['Content-Type' => 'application/json']
                    );
                }

                return true;
            }

            return false;

        } catch (\Exception $e) {
            fusewp_log_error($this->googleSheetInstance->id, __METHOD__ . ':' . $e->getMessage() . '|' . $func_args);

            return false;
        }
    }

    /**
     * @param $list_id
     * @param $email_address
     * @param $sheet_name
     *
     * @return array|false the matching rows ([] when the email isn't in the sheet), or false when the sheet couldn't
     *                     be read.
     */
    protected function find_email_in_spreadsheet($list_id, $email_address, $sheet_name)
    {
        if (empty($list_id) || empty($email_address)) return false;

        try {

            // Get headers to find the email column
            $headers = $this->googleSheetInstance->get_sheet_header_columns($list_id, $sheet_name);

            if ( ! is_array($headers) || empty($headers)) {
                return false;
            }

            $email_column_index = self::email_column_index($headers, $GLOBALS['fusewp_sync_destination'][$list_id]['custom_fields'] ?? []);

            // no email column: no one to find, so nothing to remove (not a failure retried for ever).
            if ($email_column_index === false || ! is_int($email_column_index)) {
                fusewp_log_error($this->googleSheetInstance->id, __METHOD__ . ': the sheet has no email column.');

                return fusewp_nothing_to_remove();
            }

            // Get all values from the sheet
            $response = $this->googleSheetInstance->apiClass()->apiRequest(
                sprintf('%s/values/%s', rawurlencode($list_id), rawurlencode($sheet_name))
            );

            // Verify data structure
            $values = $response->values ?? [];

            if (empty($values)) return false; // No data found in the sheet

            $matches = [];

            // Find the row with the matching email
            for ($i = 1; $i < count($values); $i++) {
                if (isset($values[$i][$email_column_index])) {
                    $sheet_email = strtolower(trim($values[$i][$email_column_index]));
                    $input_email = strtolower(trim($email_address));

                    if ($sheet_email === '') continue;

                    if ($sheet_email === $input_email) {
                        $matches[] = [
                            'row_index'          => $i + 1, // 1-indexed for Google Sheets
                            'sheet_name'         => $sheet_name,
                            'email_column_index' => $email_column_index,
                            'headers'            => $headers,
                            'row_data'           => $values[$i],
                        ];
                    }
                }
            }

            return $matches;

        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * A sheet column's letters from its number: 1 is A, 26 is Z, 27 is AA. (Incrementing a letter string, 'A'++, is
     * deprecated from PHP 8.5.)
     */
    public static function column_letter($number)
    {
        $number  = max(1, (int)$number);
        $letters = '';

        while ($number > 0) {
            $rest    = ($number - 1) % 26;
            $letters = chr(65 + $rest) . $letters;
            $number  = intdiv($number - $rest - 1, 26);
        }

        return $letters;
    }

    /**
     * The column the rule writes the email address to (its field mapping), else one named like "Email" / "E-mail" /
     * "Email Address" whatever the case and spacing; false when there's none.
     */
    public static function email_column_index($headers, $custom_fields)
    {
        $mapped = (array)fusewpVar((array)$custom_fields, 'mappable_data', []);

        foreach ((array)fusewpVar((array)$custom_fields, 'field_values', []) as $i => $header) {
            if (in_array($mapped[$i] ?? '', ['user_email', 'email', 'billing_email'], true) && false !== ($index = array_search($header, $headers, true))) return $index;
        }

        foreach ($headers as $index => $header) {
            if (in_array(preg_replace('/[^a-z0-9]/', '', strtolower((string)$header)), ['email', 'emailaddress'], true)) return $index;
        }

        return false;
    }
}
