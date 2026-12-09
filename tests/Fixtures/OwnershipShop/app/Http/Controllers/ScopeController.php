<?php

declare(strict_types=1);

namespace Fixtures\OwnershipShop\Http\Controllers;

use Fixtures\OwnershipShop\Models\Archive;
use Fixtures\OwnershipShop\Models\Draft;
use Fixtures\OwnershipShop\Models\Label;
use Fixtures\OwnershipShop\Models\Ledger;
use Fixtures\OwnershipShop\Models\Page;
use Fixtures\OwnershipShop\Models\Project;
use Fixtures\OwnershipShop\Models\Report;
use Fixtures\OwnershipShop\Models\Tag;
use Fixtures\OwnershipShop\Models\Task;
use Illuminate\Http\Request;

class ScopeController
{
    public function projectIndex()
    {
        return response()->json(Project::query()->get());
    }

    public function projectGuestGuard()
    {
        return response()->json(Project::query()->get());
    }

    public function projectShow(Project $project)
    {
        return response()->json([]);
    }

    public function reportIndex()
    {
        return response()->json(Report::all());
    }

    public function taskIndex()
    {
        return response()->json(Task::all());
    }

    public function draftsAuth()
    {
        return response()->json(Draft::all());
    }

    public function draftsGuest()
    {
        return response()->json(Draft::all());
    }

    public function pageIndex()
    {
        return response()->json(Page::all());
    }

    public function pageMine()
    {
        return response()->json(Page::mine()->get());
    }

    public function tagShow(Tag $tag)
    {
        return response()->json([]);
    }

    public function projectWithout()
    {
        return response()->json(Project::withoutGlobalScopes()->get());
    }

    public function projectStore(Request $request)
    {
        Project::create($request->all());

        return response()->json([]);
    }

    public function projectAndTag()
    {
        $projects = Project::all();

        return response()->json([$projects, Tag::all()]);
    }

    public function ledgerIndex()
    {
        return response()->json(Ledger::all());
    }

    public function archiveIndex()
    {
        return response()->json(Archive::all());
    }

    public function labelAndTag(Tag $tag)
    {
        $labels = Label::query()->get();

        return response()->json([$labels, $tag]);
    }
}
