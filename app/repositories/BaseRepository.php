<?php

namespace App\Repositories;

abstract class BaseRepository implements RepositoryInterface
{
    protected string $model;

    public function __construct()
    {
        $this->model = $this->getModelClass();
    }

    abstract protected function getModelClass(): string;

    public function all()
    {
        $modelClass = $this->model;
        return $modelClass::all();
    }

    public function find($id)
    {
        $modelClass = $this->model;
        return $modelClass::find($id);
    }

    public function create(array $data)
    {
        $modelClass = $this->model;
        return $modelClass::create($data);
    }

    public function update($id, array $data)
    {
        $record = $this->find($id);
        if (!$record) {
            return false;
        }

        $record->update($data);
        return $this->find($id);
    }

    public function delete($id)
    {
        $record = $this->find($id);
        if (!$record) {
            return false;
        }

        return $record->delete();
    }

    public function where($column, $operator, $value = null)
    {
        $modelClass = $this->model;
        if (func_num_args() === 2) {
            return $modelClass::where($column, $operator)->get();
        }
        return $modelClass::where($column, $operator, $value)->get();
    }
}
