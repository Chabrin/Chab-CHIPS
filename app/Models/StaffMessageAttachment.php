<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffMessageAttachment extends Model
{
    protected $table = 'cb_staff_message_attachments';

    protected $fillable = ['original_name', 'storage_path', 'mime_type', 'size_bytes', 'checksum'];

    protected $casts = ['size_bytes' => 'integer'];

    public static function uploadLimits(): array
    {
        $post = ini_parse_quantity((string) ini_get('post_max_size'));
        $upload = ini_parse_quantity((string) ini_get('upload_max_filesize'));

        return [
            'file' => min(10 * 1024 * 1024, $upload > 0 ? $upload : PHP_INT_MAX),
            'total' => min(25 * 1024 * 1024, $post > 0 ? max(0, $post - 64 * 1024) : PHP_INT_MAX),
            'count' => min(20, max(0, (int) ini_get('max_file_uploads'))),
        ];
    }
}
