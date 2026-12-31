<?php

namespace App\Core;

trait SoftDeletes
{
    public function isSoftDeleteEnabled(): bool
    {
        return true;
    }

    public function getDeletedAtColumn(): string
    {
        return property_exists($this, 'deletedAtColumn') ? $this->deletedAtColumn : 'deleted_at';
    }

    public function trashed(): bool
    {
        $column = $this->getDeletedAtColumn();
        return !is_null($this->{$column} ?? null);
    }

    public function restore(): bool
    {
        $column = $this->getDeletedAtColumn();
        $pk = $this->getPrimaryKey();
        if (!isset($this->attributes[$pk])) {
            return false;
        }

        $ok = (bool) $this->getDbInstance()
            ->table($this->getTable())
            ->where($pk, '=', $this->attributes[$pk])
            ->update([$column => null]);

        if ($ok) {
            $this->{$column} = null;
        }
        return $ok;
    }

    public function forceDelete(): bool
    {
        $pk = $this->getPrimaryKey();
        if (!isset($this->attributes[$pk])) {
            return false;
        }

        return (bool) $this->getDbInstance()
            ->table($this->getTable())
            ->where($pk, '=', $this->attributes[$pk])
            ->delete();
    }
}
