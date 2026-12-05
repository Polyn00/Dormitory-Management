<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/student_profile_image.php';

final class RoomPhoto
{
    public const MAX_PHOTOS_PER_ROOM = 12;

    private static function storageDirectory(): string
    {
        return __DIR__ . '/../storage/private/room-photos';
    }

    public static function getForRoom(PDO $connection, int $roomId): array
    {
        $statement = $connection->prepare(
            'SELECT photo_id, room_id, stored_filename, mime_type, is_primary, sort_order
             FROM room_photos
             WHERE room_id = :room_id
             ORDER BY is_primary DESC, sort_order, photo_id'
        );
        $statement->execute(['room_id' => $roomId]);

        return $statement->fetchAll();
    }

    public static function getForRooms(PDO $connection, array $roomIds): array
    {
        $roomIds = array_values(array_unique(array_filter(
            array_map('intval', $roomIds),
            static fn(int $roomId): bool => $roomId > 0
        )));
        if ($roomIds === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];
        foreach ($roomIds as $index => $roomId) {
            $key = 'room_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $roomId;
        }

        $statement = $connection->prepare(
            'SELECT photo_id, room_id, stored_filename, mime_type, is_primary, sort_order
             FROM room_photos
             WHERE room_id IN (' . implode(', ', $placeholders) . ')
             ORDER BY room_id, is_primary DESC, sort_order, photo_id'
        );
        $statement->execute($parameters);
        $photosByRoom = [];
        foreach ($statement->fetchAll() as $photo) {
            $photosByRoom[(int) $photo['room_id']][] = $photo;
        }

        return $photosByRoom;
    }

    public static function displayGallery(array $room, array $uploadedPhotos): array
    {
        $gallery = [];
        foreach ($uploadedPhotos as $photo) {
            $filename = $photo['stored_filename'];
            if (!StudentProfileImage::isSafeFilename($filename)
                || !is_readable(self::storageDirectory() . '/' . $filename)) {
                continue;
            }
            $gallery[] = [
                'src' => self::url($photo),
                'alt' => 'Room ' . $room['room_number'] . ' photograph',
                'illustrative' => false,
            ];
        }
        if ($gallery !== []) {
            return $gallery;
        }

        $single = (int) $room['capacity'] === 1;
        $variantCount = $single ? 3 : 7;
        $number = (string) $room['room_number'];
        $variant = (ctype_digit($number) ? (int) $number : crc32($number)) % $variantCount;
        $filename = sprintf('%s-bed-%02d.jpg', $single ? 'single' : 'two', $variant + 1);

        return [[
            'src' => '../public/images/rooms/' . $filename,
            'alt' => $single ? 'Illustrative accommodation with one single bed' : 'Illustrative accommodation with two bed spaces',
            'illustrative' => true,
        ]];
    }

    public static function url(array $photo): string
    {
        return '../public/room_photo.php?photo_id=' . (int) $photo['photo_id']
            . '&v=' . substr(hash('sha256', $photo['stored_filename']), 0, 16);
    }

    public static function findPublic(PDO $connection, int $photoId): ?array
    {
        $statement = $connection->prepare(
            'SELECT photo_id, stored_filename, mime_type
             FROM room_photos
             WHERE photo_id = :photo_id'
        );
        $statement->execute(['photo_id' => $photoId]);
        $photo = $statement->fetch();

        return $photo === false ? null : $photo;
    }

    public static function manage(
        PDO $connection,
        int $roomId,
        array $roomDetails,
        array $upload,
        $removePhotoIds,
        $coverPhotoId,
        $coverUploadIndex,
        $replacementPhotoIds
    ): void {
        $uploads = self::normalizeUploads($upload);
        $removeIds = self::normalizePhotoIds($removePhotoIds);
        $coverId = self::normalizeCoverId($coverPhotoId);
        $uploadCover = $coverUploadIndex === null || $coverUploadIndex === ''
            ? null : filter_var($coverUploadIndex, FILTER_VALIDATE_INT);
        if ($uploadCover !== null && ($uploadCover === false || !isset($uploads[$uploadCover]) || $coverId > 0)) {
            throw new DomainException('Choose a valid cover photograph.');
        }
        if (!is_array($replacementPhotoIds)) {
            throw new DomainException('Choose a valid photo to replace.');
        }
        $replacements = [];
        foreach ($replacementPhotoIds as $index => $id) {
            $id = self::normalizeCoverId($id);
            if ($id < 1 || !isset($uploads[$index]) || in_array($id, $replacements, true) || in_array($id, $removeIds, true)) {
                throw new DomainException('Choose a valid photo to replace.');
            }
            $replacements[$index] = $id;
        }
        $storedFilenames = [];
        $removedPhotos = [];

        try {
            $connection->beginTransaction();
            $roomLock = $connection->prepare('SELECT room_id FROM rooms WHERE room_id = :room_id FOR UPDATE');
            $roomLock->execute(['room_id' => $roomId]);
            if ($roomLock->fetchColumn() === false) {
                throw new DomainException('This room no longer exists.');
            }

            $existingQuery = $connection->prepare(
                'SELECT photo_id, stored_filename, is_primary, sort_order
                 FROM room_photos
                 WHERE room_id = :room_id
                 ORDER BY is_primary DESC, sort_order, photo_id
                 FOR UPDATE'
            );
            $existingQuery->execute(['room_id' => $roomId]);
            $existingPhotos = $existingQuery->fetchAll();
            $existingById = [];
            foreach ($existingPhotos as $photo) {
                $existingById[(int) $photo['photo_id']] = $photo;
            }

            foreach ($removeIds as $removeId) {
                if (!isset($existingById[$removeId])) {
                    throw new DomainException('A selected room photo could not be found.');
                }
                $removedPhotos[] = $existingById[$removeId];
            }
            $removedSet = array_fill_keys($removeIds, true);
            foreach ($replacements as $id) {
                if (!isset($existingById[$id])) {
                    throw new DomainException('Choose a replacement from this room gallery.');
                }
                $removedPhotos[] = $existingById[$id];
            }
            $replacementSet = array_fill_keys(array_values($replacements), true);
            if ($coverId > 0 && !isset($existingById[$coverId])) {
                throw new DomainException('Choose a cover photo from this room gallery.');
            }
            if (isset($removedSet[$coverId])) {
                $coverId = 0;
            }

            if (count($existingPhotos) - count($removeIds) + count($uploads) - count($replacements) > self::MAX_PHOTOS_PER_ROOM) {
                throw new DomainException('A room can have no more than ' . self::MAX_PHOTOS_PER_ROOM . ' photos.');
            }

            $existingHashes = [];
            foreach ($existingPhotos as $photo) {
                if (isset($removedSet[(int) $photo['photo_id']]) || isset($replacementSet[(int) $photo['photo_id']])) {
                    continue;
                }
                $filename = $photo['stored_filename'];
                if (!StudentProfileImage::isSafeFilename($filename)) {
                    throw new DomainException('An existing room photo cannot be verified. Remove it before saving this gallery.');
                }
                $path = rtrim(self::storageDirectory(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
                $contentHash = is_file($path) ? hash_file('sha256', $path) : false;
                if (!is_string($contentHash)) {
                    error_log('An existing room photo is missing or unreadable for room ID ' . $roomId . '.');
                    throw new DomainException('An existing room photo is missing from storage. Remove it before saving this gallery.');
                }
                $existingHashes[$contentHash] = true;
            }
            foreach ($uploads as $file) {
                if (isset($existingHashes[$file['content_hash']])) {
                    throw new DomainException('This photograph is already in the room gallery. Choose a different image.');
                }
                $existingHashes[$file['content_hash']] = true;
            }

            $nextSortOrder = 0;
            foreach ($existingPhotos as $photo) {
                $nextSortOrder = max($nextSortOrder, (int) $photo['sort_order'] + 1);
            }

            Room::update($connection, $roomId, $roomDetails);
            $newPhotos = [];
            $uploadedIds = [];
            $replace = $connection->prepare('UPDATE room_photos SET stored_filename=?, mime_type=? WHERE room_id=? AND photo_id=?');
            foreach ($uploads as $index => $file) {
                $filename = StudentProfileImage::storeUploaded($file, self::storageDirectory());
                $storedFilenames[] = $filename;
                $mime = [
                    'jpg' => 'image/jpeg',
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                ][pathinfo($filename, PATHINFO_EXTENSION)];
                if (isset($replacements[$index])) {
                    $replace->execute([$filename, $mime, $roomId, $replacements[$index]]);
                    $uploadedIds[$index] = $replacements[$index];
                    continue;
                }
                $insert = $connection->prepare(
                    'INSERT INTO room_photos (room_id, stored_filename, mime_type, sort_order)
                     VALUES (:room_id, :stored_filename, :mime_type, :sort_order)'
                );
                $insert->execute([
                    'room_id' => $roomId,
                    'stored_filename' => $filename,
                    'mime_type' => $mime,
                    'sort_order' => $nextSortOrder++,
                ]);
                $uploadedIds[$index] = (int) $connection->lastInsertId();
                $newPhotos[] = [
                    'photo_id' => $uploadedIds[$index],
                    'stored_filename' => $filename,
                    'is_primary' => 0,
                ];
            }

            $remainingPhotos = array_values(array_filter(
                $existingPhotos,
                static fn(array $photo): bool => !isset($removedSet[(int) $photo['photo_id']])
            ));
            $remainingPhotos = array_merge($remainingPhotos, $newPhotos);

            $primaryId = 0;
            if ($uploadCover !== null) {
                $primaryId = $uploadedIds[$uploadCover];
            } elseif ($coverId > 0) {
                $primaryId = $coverId;
            } else {
                foreach ($remainingPhotos as $photo) {
                    if ((int) $photo['is_primary'] === 1) {
                        $primaryId = (int) $photo['photo_id'];
                        break;
                    }
                }
                if ($primaryId === 0 && $remainingPhotos !== []) {
                    $primaryId = (int) $remainingPhotos[0]['photo_id'];
                }
            }

            $setPrimary = $connection->prepare(
                'UPDATE room_photos
                 SET is_primary = CASE WHEN photo_id = :cover_id THEN 1 ELSE 0 END
                 WHERE room_id = :room_id'
            );
            $setPrimary->execute(['cover_id' => $primaryId, 'room_id' => $roomId]);

            $delete = $connection->prepare(
                'DELETE FROM room_photos WHERE photo_id = :photo_id AND room_id = :room_id'
            );
            foreach ($removeIds as $removeId) {
                $delete->execute(['photo_id' => $removeId, 'room_id' => $roomId]);
            }

            Room::refreshStatus($connection, $roomId);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            self::deleteStoredFiles($storedFilenames);
            throw $exception;
        }

        self::deleteStoredFiles(array_column($removedPhotos, 'stored_filename'));
    }

    public static function deleteStoredFiles(array $filenames): void
    {
        foreach ($filenames as $filename) {
            if (!StudentProfileImage::isSafeFilename(is_string($filename) ? $filename : null)) {
                continue;
            }
            $path = rtrim(self::storageDirectory(), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . $filename;
            if (is_file($path) && !unlink($path)) {
                error_log('Room photo file could not be removed from private storage.');
            }
        }
    }

    private static function normalizeUploads(array $upload): array
    {
        if (!isset($upload['error'])) {
            return [];
        }
        $uploads = [];
        $errors = is_array($upload['error']) ? $upload['error'] : [$upload['error']];
        foreach ($errors as $index => $error) {
            if ((int) $error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ((int) $error !== UPLOAD_ERR_OK) {
                throw new DomainException('One or more room photos could not be uploaded. Check the file size and try again.');
            }
            $file = [];
            foreach (['name', 'tmp_name', 'size', 'error'] as $key) {
                $file[$key] = is_array($upload[$key] ?? null)
                    ? ($upload[$key][$index] ?? null)
                    : ($upload[$key] ?? null);
            }
            if (!is_string($file['tmp_name']) || !is_numeric($file['size'])
                || !is_uploaded_file($file['tmp_name'])) {
                throw new DomainException('The selected room photo upload could not be verified.');
            }
            StudentProfileImage::validate($file['tmp_name'], (int) $file['size']);
            $file['content_hash'] = hash_file('sha256', $file['tmp_name']);
            if (!is_string($file['content_hash'])) {
                throw new DomainException('A selected room photo could not be read.');
            }
            $uploads[$index] = $file;
        }

        if (count($uploads) > self::MAX_PHOTOS_PER_ROOM) {
            throw new DomainException('Upload no more than ' . self::MAX_PHOTOS_PER_ROOM . ' room photos at a time.');
        }

        return $uploads;
    }

    private static function normalizePhotoIds($photoIds): array
    {
        if ($photoIds === null) {
            return [];
        }
        if (!is_array($photoIds)) {
            throw new DomainException('The selected room photos could not be identified.');
        }

        $normalized = [];
        foreach ($photoIds as $photoId) {
            $id = filter_var($photoId, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new DomainException('A selected room photo could not be identified.');
            }
            $normalized[] = (int) $id;
        }

        return array_values(array_unique($normalized));
    }

    private static function normalizeCoverId($coverPhotoId): int
    {
        if ($coverPhotoId === null || $coverPhotoId === '') {
            return 0;
        }
        $id = filter_var($coverPhotoId, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new DomainException('Select a valid cover photo.');
        }

        return (int) $id;
    }
}
