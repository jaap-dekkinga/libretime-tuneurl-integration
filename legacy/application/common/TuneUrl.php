<?php

/**
 * Server-side client for the TuneURL cloud API.
 *
 * The account uid and API URL come from the `tuneurl` section of config.yml,
 * so they never reach the browser or the repository (KI-2, ADR-0002).
 * Cloud records are deleted here whenever the last playlist row that
 * references them is removed, so interactions no longer pile up (KI-1).
 */
class Application_Common_TuneUrl
{
    private const CONNECT_TIMEOUT = 10;
    private const CREATE_TIMEOUT = 60;
    private const DELETE_TIMEOUT = 15;

    public static function isConfigured()
    {
        return self::uid() !== '' && self::apiUrl() !== '';
    }

    private static function uid()
    {
        return trim((string) Config::get('tuneurl.uid'));
    }

    private static function apiUrl()
    {
        return rtrim(trim((string) Config::get('tuneurl.api_url')), '/');
    }

    private static function endpoint($path)
    {
        return self::apiUrl() . '/' . $path;
    }

    /**
     * Register a new interaction with the TuneURL cloud.
     *
     * @param array  $fields    form fields (name, description, info, ...); uid is added here
     * @param string $audioPath path of the trimmed audio clip to upload
     * @param string $audioMime MIME type of the clip
     * @param string $audioName file name sent with the clip
     *
     * @return array{status: int, tuneurlId: ?string, body: string}
     */
    public static function create(array $fields, $audioPath, $audioMime, $audioName)
    {
        $post = $fields;
        $post['uid'] = self::uid();
        $post['mp3file'] = new CURLFile($audioPath, $audioMime, $audioName);

        $tuneurlId = null;
        $ch = curl_init(self::endpoint('create-tuneurl'));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::CREATE_TIMEOUT,
            CURLOPT_HEADERFUNCTION => function ($ch, $header) use (&$tuneurlId) {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2 && strtolower(trim($parts[0])) === 'x-tuneurl-id') {
                    $tuneurlId = trim($parts[1]);
                }

                return strlen($header);
            },
        ]);

        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            Logging::warn("TuneURL create failed: {$error}");

            return ['status' => 0, 'tuneurlId' => null, 'body' => $error];
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($status < 200 || $status >= 300) {
            Logging::warn("TuneURL create returned HTTP {$status}: {$body}");
        }

        return ['status' => $status, 'tuneurlId' => $tuneurlId, 'body' => (string) $body];
    }

    /**
     * Delete one interaction from the TuneURL cloud. Failures are logged, not thrown.
     *
     * @param int|string $tuneurlId
     *
     * @return bool true when the cloud confirmed the delete
     */
    public static function delete($tuneurlId)
    {
        if (!self::isConfigured()) {
            Logging::warn("TuneURL not configured; cloud record {$tuneurlId} was not deleted");

            return false;
        }

        $url = self::endpoint('delete-tuneurl') . '?' . http_build_query([
            'id' => $tuneurlId,
            'uid' => self::uid(),
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::DELETE_TIMEOUT,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status < 200 || $status >= 300) {
            Logging::warn("TuneURL delete of {$tuneurlId} failed (HTTP {$status}) {$error} {$body}");

            return false;
        }

        return true;
    }

    /**
     * TuneURL ids used by the given playlist rows.
     *
     * @param int[] $rowIds cc_playlistcontents ids
     *
     * @return int[]
     */
    public static function idsForRows(array $rowIds)
    {
        return self::idsWhere('id', $rowIds);
    }

    /**
     * TuneURL ids used by the given playlists.
     *
     * @param int[] $playlistIds
     *
     * @return int[]
     */
    public static function idsForPlaylists(array $playlistIds)
    {
        return self::idsWhere('playlist_id', $playlistIds);
    }

    /**
     * TuneURL ids used by rows that play the given file.
     *
     * @param int $fileId
     *
     * @return int[]
     */
    public static function idsForFile($fileId)
    {
        return self::idsWhere('file_id', [$fileId]);
    }

    private static function idsWhere($column, array $values)
    {
        $values = array_values(array_unique(array_map('intval', $values)));
        if (count($values) === 0) {
            return [];
        }
        $in = implode(',', $values);
        $sql = "SELECT DISTINCT tuneurl_id FROM cc_playlistcontents
                WHERE {$column} IN ({$in}) AND tuneurl_id IS NOT NULL AND tuneurl_id <> 0";

        try {
            $rows = Application_Common_Database::prepareAndExecute($sql, [], Application_Common_Database::ALL);
        } catch (Exception $e) {
            Logging::warn('TuneURL id lookup failed: ' . $e->getMessage());

            return [];
        }

        return array_map(function ($row) {
            return (int) $row['tuneurl_id'];
        }, $rows);
    }

    /**
     * Delete cloud records for TuneURL ids that no playlist row references any more.
     * Call this after the rows are deleted and committed. Never throws.
     *
     * @param int[] $tuneurlIds
     */
    public static function deleteUnreferenced(array $tuneurlIds)
    {
        try {
            foreach (array_unique($tuneurlIds) as $id) {
                $stillUsed = Application_Common_Database::prepareAndExecute(
                    'SELECT COUNT(*) FROM cc_playlistcontents WHERE tuneurl_id = :id',
                    [':id' => (int) $id],
                    Application_Common_Database::COLUMN
                );
                if ((int) $stillUsed === 0) {
                    self::delete($id);
                }
            }
        } catch (Exception $e) {
            Logging::warn('TuneURL cleanup failed: ' . $e->getMessage());
        }
    }
}
