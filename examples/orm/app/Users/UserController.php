<?php

declare(strict_types=1);

namespace Example\Orm\Users;

use Example\Orm\Orm\Client;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post as RoutePost;
use Stride\Attributes\Returns;
use Stride\Http\HttpException;

#[Controller('/users')]
final class UserController
{
    public function __construct(private readonly Client $orm) {}

    /**
     * @return list<array{id:int, name:string, email:string, age:int, posts:list<array{id:int, title:string}>}>
     */
    #[Get]
    public function index(): array
    {
        return array_map(
            static fn (User $user): array => self::userArray($user),
            $this->orm->users->findMany(orderBy: ['id' => 'asc'], with: ['posts']),
        );
    }

    /** @return array{id:int, name:string, email:string, age:int, posts:list<array{id:int, title:string}>} */
    #[Get('/{id:int}')]
    public function show(int $id): array
    {
        $user = $this->orm->users->findOne(['id' => $id], ['posts']);
        if ($user === null) {
            throw new HttpException(404, 'User not found.', 'user_not_found');
        }

        return self::userArray($user);
    }

    #[RoutePost('/')]
    #[Returns(201)]
    public function create(CreateUserDto $dto): array
    {
        $user = $this->orm->users->create([
            'name' => $dto->name,
            'email' => $dto->email,
            'age' => $dto->age,
        ]);

        return self::userArray($user);
    }

    /** @return list<array{id:int, title:string, author_id:int}> */
    #[Get('/{id:int}/posts')]
    public function posts(int $id): array
    {
        $user = $this->orm->users->findOne(['id' => $id], ['posts']);
        if ($user === null) {
            throw new HttpException(404, 'User not found.', 'user_not_found');
        }

        return array_map(
            static fn (Post $post): array => [
                'id' => (int) $post->id,
                'title' => $post->title,
                'author_id' => $id,
            ],
            $user->posts,
        );
    }

    #[RoutePost('/{id:int}/posts')]
    #[Returns(201)]
    public function createPost(int $id, CreatePostDto $dto): array
    {
        $author = $this->orm->users->find($id);
        if ($author === null) {
            throw new HttpException(404, 'User not found.', 'user_not_found');
        }

        $post = new Post();
        $post->title = $dto->title;
        $post->author = $author;
        $this->orm->posts->save($post);

        return [
            'id' => (int) $post->id,
            'title' => $post->title,
            'author_id' => $id,
        ];
    }

    /** @return array{id:int, name:string, email:string, age:int, posts:list<array{id:int, title:string}>} */
    private static function userArray(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'age' => $user->age,
            'posts' => array_map(
                static fn (Post $post): array => ['id' => (int) $post->id, 'title' => $post->title],
                $user->posts,
            ),
        ];
    }
}
