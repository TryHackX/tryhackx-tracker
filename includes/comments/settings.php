<?php

const COMMENT_MAX_MIN      = 20;
const COMMENT_MAX_MAX      = 5000;
const COMMENT_MAX_DEFAULT  = 500;
const COMMENT_SOURCE_FACTOR = 4;
const COMMENT_SOURCE_CHARS  = 20000;
const COMMENT_SOURCE_BYTES  = 60000;
const COMMENT_RAW_BYTES     = 262144;
const COMMENT_MAX_LINES    = 20;
const COMMENT_MAX_LINKS    = 3;
const COMMENT_MAX_DEPTH    = 8;
const COMMENT_REASON_MAX   = 255;
const COMMENT_EXCERPT      = 140;
const COMMENT_PAGE_MIN     = 5;
const COMMENT_PAGE_MAX     = 100;
const COMMENT_PAGE_DEFAULT = 20;
const COMMENT_POSITIONS    = ['after_rating', 'before_files', 'after_files'];
const COMMENT_POSITION_DEFAULT = 'after_files';
const COMMENT_REPLY_DEPTH_MAX     = 8;
const COMMENT_REPLY_DEPTH_DEFAULT = 3;
const COMMENT_IMAGES_MAX_MAX = 50;
const COMMENT_IMAGES_DEFAULT = 18;
const COMMENT_IMAGE_MB_DEFAULT = 4;
const COMMENT_IMAGE_RATIO_MAX = 8;
const COMMENT_THUMB_H_DEFAULT = 240;
const COMMENT_THUMB_W_DEFAULT = 360;

function commentsEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['comments_enabled'] ?? '1') === '1');
}

function commentMax(array $cfg): int
{
    $v = (int)($cfg['comment_max_chars'] ?? COMMENT_MAX_DEFAULT);
    return max(COMMENT_MAX_MIN, min(COMMENT_MAX_MAX, $v ?: COMMENT_MAX_DEFAULT));
}

function commentSourceCap(array $cfg): int
{
    return min(commentMax($cfg) * COMMENT_SOURCE_FACTOR, COMMENT_SOURCE_CHARS);
}

function commentLinksOn(array $cfg): bool { return ($cfg['comment_links'] ?? '1') === '1'; }
function commentEditMinutes(array $cfg): int { return max(0, min(1440, (int)($cfg['comment_edit_minutes'] ?? 15))); }
function commentDeleteOwnMinutes(array $cfg): int { return max(0, min(1440, (int)($cfg['comment_delete_own_minutes'] ?? 60))); }

function commentsPerPage(array $cfg): int
{
    $v = (int)($cfg['comments_per_page'] ?? COMMENT_PAGE_DEFAULT);
    return max(COMMENT_PAGE_MIN, min(COMMENT_PAGE_MAX, $v ?: COMMENT_PAGE_DEFAULT));
}

function commentRatePerHour(array $cfg): int { return max(1, min(1000, (int)($cfg['comment_rate_per_hour'] ?? 30) ?: 30)); }
function commentGuestReview(array $cfg): bool { return ($cfg['comments_guest_review'] ?? '1') === '1'; }

function commentsPosition(array $cfg): string
{
    $v = (string)($cfg['comments_position'] ?? COMMENT_POSITION_DEFAULT);
    return in_array($v, COMMENT_POSITIONS, true) ? $v : COMMENT_POSITION_DEFAULT;
}

function commentsExpanded(array $cfg): bool { return ($cfg['comments_expanded'] ?? '0') === '1'; }

function commentsReplyDepth(array $cfg): int
{
    $v = $cfg['comments_reply_depth'] ?? COMMENT_REPLY_DEPTH_DEFAULT;
    if (!is_numeric($v)) return COMMENT_REPLY_DEPTH_DEFAULT;
    return max(0, min(COMMENT_REPLY_DEPTH_MAX, (int)$v));
}

function commentImagesUploadOn(array $cfg): bool { return ($cfg['comment_images_upload'] ?? '0') === '1'; }
function commentImagesLinksOn(array $cfg): bool { return ($cfg['comment_images_links'] ?? '1') === '1'; }

function commentImagesMax(array $cfg): int
{
    $v = $cfg['comment_images_max'] ?? COMMENT_IMAGES_DEFAULT;
    return is_numeric($v) ? max(0, min(COMMENT_IMAGES_MAX_MAX, (int)$v)) : COMMENT_IMAGES_DEFAULT;
}

function commentImageMaxBytes(array $cfg): int
{
    $mb = max(1, min(20, (int)($cfg['comment_image_max_mb'] ?? COMMENT_IMAGE_MB_DEFAULT) ?: COMMENT_IMAGE_MB_DEFAULT));
    return min($mb * 1048576, imagesMaxBytes($cfg));
}

function commentThumbH(array $cfg): int { return max(80, min(600, (int)($cfg['comment_thumb_h'] ?? COMMENT_THUMB_H_DEFAULT) ?: COMMENT_THUMB_H_DEFAULT)); }
function commentThumbW(array $cfg): int { return max(80, min(800, (int)($cfg['comment_thumb_w'] ?? COMMENT_THUMB_W_DEFAULT) ?: COMMENT_THUMB_W_DEFAULT)); }
